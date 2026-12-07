<?php declare(strict_types=1);

/*
 * Copyright 2015-2026 Daniel Berthereau
 * Copyright 2016-2017 BibLibre
 *
 * This software is governed by the CeCILL license under French law and abiding
 * by the rules of distribution of free software. You can use, modify and/or
 * redistribute the software under the terms of the CeCILL license as circulated
 * by CEA, CNRS and INRIA at the following URL "http://www.cecill.info".
 *
 * As a counterpart to the access to the source code and rights to copy, modify
 * and redistribute granted by the license, users are provided only with a
 * limited warranty and the software’s author, the holder of the economic
 * rights, and the successive licensors have only limited liability.
 *
 * In this respect, the user’s attention is drawn to the risks associated with
 * loading, using, modifying and/or developing or reproducing the software by
 * the user in light of its specific status of free software, that may mean that
 * it is complicated to manipulate, and that also therefore means that it is
 * reserved for developers and experienced professionals having in-depth
 * computer knowledge. Users are therefore encouraged to load and test the
 * software’s suitability as regards their requirements in conditions enabling
 * the security of their systems and/or data to be ensured and, more generally,
 * to use and operate it in the same conditions as regards security.
 *
 * The fact that you are presently reading this means that you have had
 * knowledge of the CeCILL license and that you accept its terms.
 */

namespace IiifServer\Controller;

use Common\Stdlib\PsrMessage;
use IiifServer\Iiif\AbstractResourceType;
use Laminas\Mvc\Controller\AbstractActionController;

class PresentationController extends AbstractActionController
{
    use IiifServerControllerTrait;

    public function indexAction()
    {
        return $this->errorResponse('Resource not found.', \Laminas\Http\Response::STATUS_CODE_404); // @translate
    }

    public function collectionAction()
    {
        // A collection can be an item set or an item with external manifests.
        $resource = $this->fetchResource('resources');
        if (!$resource) {
            return $this->errorResponse('Resource not found.', \Laminas\Http\Response::STATUS_CODE_404); // @translate
        }

        $version = $this->requestedVersion();

        $iiifCollection = $this->viewHelpers()->get('iiifCollection');
        try {
            $manifest = $iiifCollection($resource, $version);
        } catch (\IiifServer\Iiif\Exception\RuntimeException $e) {
            return $this->errorResponse($e, \Laminas\Http\Response::STATUS_CODE_400);
        }

        return $this->iiifJsonLd($manifest, $version);
    }

    public function listAction()
    {
        // TODO Set the resource type to fetch resources from identifiers?
        $resources = $this->fetchResourcesAndIiifUrls();
        if (!count($resources)) {
            return $this->errorResponse('Resource not found.', \Laminas\Http\Response::STATUS_CODE_404); // @translate
        }

        $query = $this->params()->fromQuery();
        $version = $this->requestedVersion();
        $currentUrl = $this->url()->fromRoute(null, [], ['query' => $query, 'force_canonical' => true], true);

        $iiifCollectionList = $this->viewHelpers()->get('iiifCollectionList');
        try {
            $manifest = $iiifCollectionList($resources, $version, $currentUrl);
        } catch (\IiifServer\Iiif\Exception\RuntimeException $e) {
            return $this->errorResponse($e, \Laminas\Http\Response::STATUS_CODE_400);
        }

        return $this->iiifJsonLd($manifest, $version);
    }

    public function manifestAction()
    {
        $params = $this->params()->fromRoute();

        // It can be a forward from the module Image Server.
        $resource = $params['resource'] ?? $this->fetchResource('items');
        if (!$resource) {
            return $this->errorResponse('Resource not found.', \Laminas\Http\Response::STATUS_CODE_404); // @translate
        }

        $viewHelpers = $this->viewHelpers();

        $internal = (bool) $this->params()->fromQuery('internal');
        if (!$internal) {
            $externalManifest = $viewHelpers->get('iiifManifestExternal')->__invoke($resource, true);
            if ($externalManifest) {
                return $this->redirect()->toUrl($externalManifest);
            }
        }

        // Check rights for Access. Warning: there are checks for media (option
        // iiifserver_access_resource_skip).
        /** @see \IiifServer\Controller\MediaController::fetchAction() */
        $hasAccessModule = $this->getPluginManager()->has('accessLevel');
        if ($hasAccessModule) {
            $accessLevelResource = $this->accessLevel($resource);
            if ($accessLevelResource === 'forbidden') {
                return $this->errorResponse(
                    'Access to this resource is forbidden.', // @translate
                    \Laminas\Http\Response::STATUS_CODE_403
                );
            }
            // TODO Manage level reserved.
        }

        // Version may be 2 or 3.
        $version = $this->requestedVersion();

        // Resolve a version-less request ("/iiif/{id}/manifest") to the default
        // version, so the cache uses the same versioned path as an explicit
        // request. Otherwise the cache path "iiif/{version}/{id}.manifest.json"
        // with an empty version collapses to "iiif/{id}.manifest.json", an
        // orphan that the regeneration job (which writes iiif/2/ and iiif/3/)
        // never updates, so it stays stale forever.
        if ($version === '' || $version === null) {
            $version = (string) $this->settings()->get('iiifserver_manifest_default_version', '3');
        }

        // When the module Access is used, an item with reserved resources has
        // two manifests: one without them, one with all medias. The variant
        // depends only on the access status of the resources, so both are
        // cached and the visitor gets the one matching its rights.
        $accessFilter = $hasAccessModule
            ? $this->iiifAccessCache()->accessFilterForVisitor((int) $resource->id())
            : AbstractResourceType::ACCESS_FILTER_ALL;

        $settings = $this->settings();
        $isCacheEnabled = (bool) $settings->get('iiifserver_manifest_cache', false);

        $isViewAll = $this->userIsAllowed('Omeka\Entity\Resource', 'view-all');

        // A user that owns a private resource sees it whatever its rights, so
        // its manifest cannot be shared with anybody else.
        $user = $this->identity();
        $owner = $user ? $resource->owner() : null;
        $isOwner = $owner && (int) $owner->id() === (int) $user->getId();

        // Compute conditional-cache validators (ETag + Last-Modified) from the
        // item modified date and the max modified date of its media. Only the
        // manifest without private or reserved medias is the same for everybody,
        // so it is the only one a shared proxy may store. Without module Access,
        // the filter is always "all", but only the public medias are visible.
        $canCache304 = !$isViewAll
            && !$isOwner
            && (!$hasAccessModule || $accessFilter === AbstractResourceType::ACCESS_FILTER_FREE);
        $mtime = $this->manifestMtime($resource);

        // With the cache, the date is the one of the cached file, that is
        // removed when the data of a media change (dimensions, tiles), so the
        // manifest is rebuilt without changing the date of the resources.
        $filepath = null;
        $isCacheFresh = false;
        if ($isCacheEnabled) {
            $config = $resource->getServiceLocator()->get('Config');
            $basePath = $config['file_store']['local']['base_path'] ?: (OMEKA_PATH . '/files');
            $filepath = $this->iiifAccessCache()
                ->filepath($basePath, (string) $version, (int) $resource->id(), $accessFilter);
            $fileMtime = is_readable($filepath) ? (int) filemtime($filepath) : 0;
            $isCacheFresh = $fileMtime > $mtime;
            if ($isCacheFresh) {
                $mtime = $fileMtime;
            } else {
                $canCache304 = false;
                $mtime = time();
            }
        }
        // Without cache, the jobs update the data of the medias (dimensions,
        // tiles) without changing their date, so the etag includes them.
        $etag = '"manifest-' . ($version ?: 'auto') . '-' . $resource->id() . '-' . $accessFilter . '-' . $mtime
            . ($isCacheEnabled ? '' : '-' . $this->mediaDataFingerprint($resource)) . '"';
        if ($canCache304) {
            $request = $this->getRequest();
            $ifNoneMatch = $request->getHeader('If-None-Match');
            $ifModifiedSince = $request->getHeader('If-Modified-Since');
            $matchesEtag = $ifNoneMatch && trim($ifNoneMatch->getFieldValue()) === $etag;
            // The date is checked only without etag, as required by rfc 9110,
            // and only with the cache, since the date ignores the media data.
            $matchesDate = !$ifNoneMatch
                && $isCacheEnabled
                && $ifModifiedSince
                && ($since = strtotime($ifModifiedSince->getFieldValue()))
                && $since >= $mtime;
            if ($matchesEtag || $matchesDate) {
                $response = $this->getResponse();
                $response->setStatusCode(\Laminas\Http\Response::STATUS_CODE_304);
                $response->getHeaders()
                    ->addHeaderLine('ETag', $etag)
                    ->addHeaderLine('Last-Modified', gmdate('D, d M Y H:i:s', $mtime) . ' GMT')
                    ->addHeaderLine('Cache-Control', 'public, max-age=3600, s-maxage=86400');
                return $response;
            }
        }

        // Manifests can be cached by browsers and proxies (1h/24h).
        $this->getResponse()->getHeaders()
            ->addHeaderLine('Cache-Control', $canCache304 ? 'public, max-age=3600, s-maxage=86400' : 'private, max-age=0, must-revalidate')
            ->addHeaderLine('ETag', $etag)
            ->addHeaderLine('Last-Modified', gmdate('D, d M Y H:i:s', $mtime) . ' GMT');

        $manifest = null;
        $toCache = false;

        // Don't use cache for privileged users: they should see private media
        // in fresh manifests. Cached manifests only contain public media.
        $skipCache = $isViewAll || $isOwner;

        // Nevertheless, the cached manifest is the same for them when there is
        // no private data in the item. It is only read: a manifest built with
        // their rights is never written in the shared cache.
        $isCacheReadOnly = false;
        if ($skipCache
            && $isCacheEnabled
            && !$this->iiifAccessCache()->hasPrivateContent((int) $resource->id())
        ) {
            $skipCache = false;
            $isCacheReadOnly = true;
        }

        $useCache = !$skipCache && $isCacheEnabled;
        if ($useCache) {
            // A manifest older than the item or one of its medias is rebuilt.
            if ($isCacheFresh) {
                $manifest = file_get_contents($filepath);
                $manifest = $manifest !== false ? json_decode($manifest, true) : null;
                if (is_array($manifest)) {
                    return $this->iiifJsonLd($manifest, $version);
                }
            }
            $toCache = !$isCacheReadOnly;
        }

        // Compatibility with old version of DerivativeMedia.
        $useCache = !$skipCache && !$toCache && $settings->get('iiifserver_manifest_cache_media', false);
        if ($useCache && $viewHelpers->has('derivativeList')) {
            $type = 'iiif-' . (int) $version;
            $derivative = $viewHelpers->get('derivativeList')->__invoke($resource, ['type' => $type]);
            if ($derivative) {
                $config = $resource->getServiceLocator()->get('Config');
                $basePath = $config['file_store']['local']['base_path'] ?: (OMEKA_PATH . '/files');
                $filepath = $basePath . '/' . $derivative[$type]['file'];
                if ($derivative[$type]['ready']) {
                    $manifest = file_get_contents($filepath);
                    $manifest = $manifest !== false ? json_decode($manifest, true) : null;
                    if (is_array($manifest)) {
                        return $this->iiifJsonLd($manifest, $version);
                    }
                }
                if (!$derivative[$type]['in_progress']) {
                    $toCache = true;
                }
            }
            // Else derivative is not enabled in module DerivativeMedia.
        }

        // A cached manifest is kept, so its urls should not expire, for example
        // the signed urls of a remote store (module Access).
        $store = $toCache ? $resource->getServiceLocator()->get('Omeka\File\Store') : null;
        $hasStableUris = $store && method_exists($store, 'setStableUris');
        if ($hasStableUris) {
            $store->setStableUris(true);
        }
        $iiifManifest = $this->viewHelpers()->get('iiifManifest');
        try {
            $manifest = $iiifManifest($resource, $version, $accessFilter);
        } catch (\IiifServer\Iiif\Exception\RuntimeException $e) {
            return $this->errorResponse($e, \Laminas\Http\Response::STATUS_CODE_400);
        } finally {
            if ($hasStableUris) {
                $store->setStableUris(false);
            }
        }

        if ($toCache) {
            // Ensure dirpath and deny the direct web access to the cache, read
            // via the controller only. Don't keep issue, it's only cache.
            if (!file_exists(dirname($filepath))) {
                $this->getEvent()->getApplication()->getServiceManager()
                    ->get('Common\DirectoryManager')
                    ->checkDestinationDir(dirname($filepath, 2), true);
                @mkdir(dirname($filepath), 0775, true);
            }
            $prettyPrint = (bool) $settings->get('iiifserver_manifest_pretty_json');
            $prettyJson = $prettyPrint
                ? JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
                : JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
            // Because the json serialization of the manifest includes checks,
            // the manifest is kept as simple array to avoid the double json
            // encoding, here and in iiifJsonLd,
            $jsonEncoded = json_encode($manifest, $prettyJson);
            // Atomic write, so a concurrent request never reads a partial
            // manifest.
            (new \Common\Stdlib\FileLock())->write($filepath, $jsonEncoded);
            $manifest = json_decode($jsonEncoded, true) ?? $manifest;
        }

        return $this->iiifJsonLd($manifest, $version);
    }

    public function genericAction()
    {
        $type = $this->params('type');
        $name = $this->params('name');
        if ($type === 'canvas' && $name) {
            return $this->canvasAction();
        } elseif ($type === 'annotation-list' && $name) {
            return $this->annotationListAction();
        }
        // The annotation-page (OCR) route used to live here; OCR is now served
        // by the IiifSearch module.
        return $this->errorResponse(new PsrMessage(
            'The type "{type}" is currently only managed as uri, not url', // @translate
            ['type' => $type]
        ), \Laminas\Http\Response::STATUS_CODE_501);
    }

    protected function canvasAction()
    {
        // The canvases are no more media ids in this implementation of iiif v3,
        // but the media position in a item like in iiif v2, or any name via the
        // structure. It may be used in Iiif Search too.
        // Note: the position is not the item's one, non-iiif media are skipped.

        // A canvas name can be hard coded in a table of contents, for example
        // "cover".
        // TODO Manage the hard coded index in manifest main iiif items (currently only media index).

        $name = $this->params('name');
        if (!$name) {
            return $this->errorResponse('Resource not found.', \Laminas\Http\Response::STATUS_CODE_404); // @translate
        }

        // When the id is a clean url identifier, the id is already extracted.
        $id = $this->params('id');
        try {
            $item = $this->api()->read('items', ['id' => $id])->getContent();
        } catch (\Omeka\Api\Exception\NotFoundException $e) {
            return $this->errorResponse($e, \Laminas\Http\Response::STATUS_CODE_404);
        }

        $viewHelpers = $this->viewHelpers();

        $version = $this->requestedVersion();

        // In the manifest, the position is not the one set by the item.
        // The simplest way to check it is to recreate the manifest.
        // Furthermore, it allows to manage alphanumeric canvas names.

        // Normally, the identifier is the same in version 2 and version 3, so
        // use the manifest version 3, that can output the original resource.

        /** @var \IiifServer\Iiif\Manifest $manifest */
        try {
            $manifest = $viewHelpers->get('iiifManifest')->__invoke($item, '3');
        } catch (\IiifServer\Iiif\Exception\RuntimeException $e) {
            return $this->errorResponse($e, \Laminas\Http\Response::STATUS_CODE_400);
        }
        $found = false;
        // In iiif, here, items means canvases (so one or more files).
        foreach ($manifest->items() as $canvas) {
            if ($name === basename($canvas->id())) {
                $found = true;
                break;
            }
        }

        if (!$found) {
            return $this->errorResponse('Resource not found.', \Laminas\Http\Response::STATUS_CODE_404); // @translate
        }

        if ($version === '2') {
            $iiifCanvas = $viewHelpers->get('iiifCanvas2');
            try {
                $canvas = $iiifCanvas($canvas->getResource(), $name);
            } catch (\IiifServer\Iiif\Exception\RuntimeException $e) {
                return $this->errorResponse($e, \Laminas\Http\Response::STATUS_CODE_400);
            }
        }

        return $this->iiifJsonLd($canvas, $version);
    }

    /**
     * Get the annotations list from module Annotate/Cartography for a media.
     *
     * @todo Use url like /item-id/canvas/canvas-id/annotation-list ?
     */
    protected function annotationListAction()
    {
        // Unlike canvas, the name is the main media id.

        $name = $this->params('name');
        if (!$name) {
            return $this->errorResponse('Resource not found.', \Laminas\Http\Response::STATUS_CODE_404); // @translate
        }

        $api = $this->api();

        // When the id is a clean url identifier, the id is already extracted.
        $id = $this->params('id');
        try {
            $api->read('items', ['id' => $id])->getContent();
        } catch (\Omeka\Api\Exception\NotFoundException $e) {
            return $this->errorResponse($e, \Laminas\Http\Response::STATUS_CODE_404);
        }

        try {
            $media = $api->read('media', ['item' => $id, 'id' => $name])->getContent();
        } catch (\Omeka\Api\Exception\NotFoundException $e) {
            // Fallback: the canvas target may be a DigitalObject referenced by
            // the item via property values (no item FK on DO).
            try {
                $media = $api->read('digital_objects', ['id' => $name])->getContent();
            } catch (\Throwable $e2) {
                return $this->errorResponse($e, \Laminas\Http\Response::STATUS_CODE_404);
            }
        }

        $viewHelpers = $this->viewHelpers();
        $iiifAnnotationList = $viewHelpers->get('iiifAnnotationList');

        $version = $this->requestedVersion();

        try {
            $annotationPageLine = $iiifAnnotationList($media, null, $version);
        } catch (\IiifServer\Iiif\Exception\RuntimeException $e) {
            return $this->errorResponse($e, \Laminas\Http\Response::STATUS_CODE_400);
        }

        return $this->iiifJsonLd($annotationPageLine, $version);
    }

    /**
     * @param string $resourceType
     * @return \Omeka\Api\Representation\AbstractResourceEntityRepresentation[]
     */
    protected function fetchResourcesAndIiifUrls($resourceType = null): array
    {
        $params = $this->params();
        $identifiers = $params->fromQuery('id');

        // Compatibility with comma-separated list (/collection/i1,m2 or /set/1,2).
        if (empty($identifiers)) {
            $id = $params->fromRoute('id');
            if (empty($id)) {
                return [];
            }
            $identifiers = array_filter(explode(',', $id));
        } elseif (is_string($identifiers)) {
            $identifiers = array_filter(explode(',', $identifiers));
        }

        $identifiers = array_filter(array_map('trim', $identifiers));
        if (empty($identifiers)) {
            return [];
        }

        // Remove all ids that are urls, because they are already iiif urls.
        $urlIdentifiers = [];
        $nonUrlIdentifiers = [];
        foreach ($identifiers as $identifier) {
            $protocol = substr($identifier, 0, 7);
            if ($protocol === 'https:/' || $protocol === 'http://') {
                $urlIdentifiers[] = $identifier;
            } else {
                $nonUrlIdentifiers[] = $identifier;
            }
        }

        // TODO Manage media naming for iiif lists.

        // Extract the resources from the identifier.
        $useCleanIdentifier = $this->useCleanIdentifier();
        if ($useCleanIdentifier) {
            $getResourcesFromIdentifiers = $this->viewHelpers()->get('getResourcesFromIdentifiers');
            $resources = $nonUrlIdentifiers
                ? $getResourcesFromIdentifiers($nonUrlIdentifiers, $resourceType)
                : [];
            // A loop is done with identifiers to keep original order and
            // possible duplicates.
            $result = [];
            foreach ($identifiers as $identifier) {
                $protocol = substr($identifier, 0, 7);
                if ($protocol === 'https:/' || $protocol === 'http://') {
                    $result[] = $identifier;
                } elseif (isset($resources[$identifier])) {
                    $result[] = $resources[$identifier];
                }
            }
            return $result;
        }

        $ids = array_filter(array_map('intval', $identifiers));
        if (!$ids) {
            return $urlIdentifiers;
        }

        // Currently, Omeka S doesn't allow to read mixed resources.
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $entityManager = $services->get('Omeka\EntityManager');
        $resources = $entityManager->getRepository(\Omeka\Entity\Resource::class)
            ->findBy(['id' => $ids]);
        // A loop is done with identifiers to keep original order and possible
        // duplicates.
        $adapter = $services->get('Omeka\ApiAdapterManager')->get('resources');
        $resourceList = [];
        foreach ($resources as $resource) {
            $resourceList[$resource->getId()] = $adapter->getRepresentation($resource);
        }
        $result = [];
        foreach ($identifiers as $identifier) {
            $protocol = substr($identifier, 0, 7);
            if ($protocol === 'https:/' || $protocol === 'http://') {
                $result[] = $identifier;
            } elseif (isset($resourceList[$identifier])) {
                $result[] = $resourceList[$identifier];
            }
        }
        return $result;
    }

    /**
     * Fingerprint of the data of the medias of an item (dimensions, tiles).
     */
    protected function mediaDataFingerprint($resource): string
    {
        if (!method_exists($resource, 'media')) {
            return '';
        }
        $data = [];
        foreach ($resource->media() as $media) {
            $data[$media->id()] = $media->mediaData();
        }
        return hash('crc32b', serialize($data));
    }

    /**
     * Return the most recent modification timestamp among the resource and its
     * media (for items). Used to derive ETag/Last-Modified validators for the
     * manifest.
     */
    protected function manifestMtime($resource): int
    {
        $tsOf = function ($r) {
            $m = method_exists($r, 'modified') ? $r->modified() : null;
            if (!$m) {
                $m = method_exists($r, 'created') ? $r->created() : null;
            }
            return $m instanceof \DateTimeInterface ? $m->getTimestamp() : 0;
        };
        $mtime = $tsOf($resource);
        if (method_exists($resource, 'media')) {
            foreach ($resource->media() as $media) {
                $t = $tsOf($media);
                if ($t > $mtime) {
                    $mtime = $t;
                }
            }
        } elseif (method_exists($resource, 'items')) {
            // ItemSet: include the most recent of its items as a proxy. Bound
            // the loop to keep this cheap on large collections.
            $i = 0;
            foreach ($resource->items() as $item) {
                $t = $tsOf($item);
                if ($t > $mtime) {
                    $mtime = $t;
                }
                if (++$i > 200) {
                    break;
                }
            }
        }
        return $mtime > 0 ? $mtime : time();
    }
}
