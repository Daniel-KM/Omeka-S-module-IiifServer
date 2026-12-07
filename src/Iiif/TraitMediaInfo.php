<?php declare(strict_types=1);

/*
 * Copyright 2020-2026 Daniel Berthereau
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

namespace IiifServer\Iiif;

use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\MediaRepresentation;

trait TraitMediaInfo
{
    /**
     * @var array
     */
    protected $extraFiles = [];

    /**
     * @var array
     */
    protected $mediaInfos = [];

    /**
     * @var array
     */
    protected $mediaInfosSingle = [];

    /**
     * Get the iiif type according to the type of the media.
     *
     * It is not recommended to loop directly on media info: it can store media
     * that are not in the structure, for example a placeholderCanvas.
     * Media can be prepared for the resource or for a specific media.
     *
     * @param MediaRepresentation|null $media
     * @return array|null An array containing media infos and the category, that
     * can be a canvas motivation painting or supplementing, or a canvas
     * rendering, or a manifest rendering.
     */
    protected function mediaInfo(?AbstractResourceEntityRepresentation $media): ?array
    {
        if ($media === null) {
            return null;
        }
        $mediaId = $media->id();
        if (!array_key_exists($mediaId, $this->mediaInfos)) {
            $this->prepareMediaInfoSingle($media);
            return $this->mediaInfosSingle[$mediaId];
        }
        return $this->mediaInfos[$mediaId];
    }

    /**
     * Get the iiif type according to the type of the media.
     *
     * This method is used for media outside manifest, for example a
     * placeholderCanvas.
     */
    protected function mediaInfoSingle(?AbstractResourceEntityRepresentation $media): ?array
    {
        if ($media === null) {
            return null;
        }
        $mediaId = $media->id();
        if (!array_key_exists($mediaId, $this->mediaInfosSingle)) {
            $this->prepareMediaInfoSingle($media);
        }
        return $this->mediaInfosSingle[$mediaId];
    }

    /**
     * Categorize media to prepare and include them only once in manifest.
     *
     * For example if there is only one media and if it is a pdf, it will be set
     * as Canvas Supplementing, else if there is an image too, it will be set as
     * Rendering. Images are nearly always Canvas Painting.
     * - Canvas annotation painting: main media to display: image, video, audio.
     * - Canvas annotation supplementing: related to main media, like a
     *   transcription or a tei. Any other motivation can be used, except
     *   painting.
     * - Canvas subtitles: the WebVTT files of a video or a sound, added to each
     *   of its canvases and to the manifest renderings.
     * - Canvas renderings: non-iiif alternative designed to be rendered in the
     *   viewer, like pdf, ebook, slide deck, 3D model (Universal Viewer).
     * - Manifest rendering: non-iiif alternative designed to be downloaded,
     *   like pdf, ebook, slide deck (Mirador).
     *
     * @todo Better manage mixed painting in canvas, for example an image that is part a video. In such a case, the manifest is generally build manually, so it's not the purpose of this module currently.
     * @todo Manage media related to other (xml alto to its image).
     * @todo Better management of this list of medias, that should be available anywhere.
     */
    private function prepareMediaInfoList(): self
    {
        // TODO Use ContentResources.
        // Note: hasThumbnails() is not only for images.

        if ($this->type !== 'Manifest') {
            return $this;
        }

        // TODO Store media-type too.

        // Since this method is called only by manifest, it should be empty.
        $this->mediaInfos = [];

        $canvasPaintings = [];
        $canvasSupplementings = [];
        $canvasRenderings = [];
        $canvasSeeAlso = [];
        $manifestRenderings = [];

        // First loop to get the full list of types.
        $iiifTypes = [
            // Painting.
            'Image' => [],
            'Video' => [],
            'Sound' => [],
            // Supplementing or Rendering or SeeAlso.
            'Text' => [],
            'Dataset' => [],
            'Model' => [],
            'other' => [],
            'invalid' => [],
        ];

        $mediaIds = [];
        $medias = $this->resource->media();
        foreach ($medias as $media) {
            // Skip private media for anonymous or unprivileged users (#34).
            if (!$media->isPublic() && !$this->isAllowedViewAll) {
                continue;
            }
            $mediaId = $media->id();
            $mediaIds[] = $mediaId;
            $this->mediaInfos[$mediaId] = null;
            $contentResource = new ContentResource();
            $contentResource->setResource($media);
            if ($contentResource->hasIdAndType()) {
                $iiifType = $contentResource->type();
                if (in_array($iiifType, ['Image', 'Video', 'Sound', 'Text', 'Model'])) {
                    $iiifTypes[$iiifType][$mediaId] = [
                        'id' => $mediaId,
                        'resource' => $media,
                        'content' => $contentResource,
                    ];
                } else {
                    $iiifTypes['other'][$mediaId] = [
                        'id' => $mediaId,
                        'resource' => $media,
                        'content' => $contentResource,
                    ];
                }
            } else {
                $iiifTypes['invalid'][$mediaId] = [
                    'id' => $mediaId,
                    'resource' => $media,
                    'content' => $contentResource,
                ];
            }
        }
        unset($medias);

        // Collect DigitalObjects linked to the item via the configured
        // properties. They are treated as media: classified by mediaType
        // through the same ContentResource pipeline.
        $viewHelpers = $this->services->get('ViewHelperManager');
        if ($viewHelpers->has('digitalObjectInline')) {
            $digitalObjectInline = $viewHelpers->get('digitalObjectInline');
            $linkedDos = $digitalObjectInline($this->resource);
            foreach ($linkedDos as $do) {
                // Surface the parent item as DO context so downstream IIIF
                // classes can call $resource->item() uniformly.
                if (method_exists($do, 'setItem')) {
                    $do->setItem($this->resource);
                }
                if (!$do->isPublic() && !$this->isAllowedViewAll) {
                    continue;
                }
                $doId = $do->id();
                if (isset($this->mediaInfos[$doId])) {
                    continue;
                }
                $mediaIds[] = $doId;
                $this->mediaInfos[$doId] = null;
                $contentResource = new ContentResource();
                $contentResource->setResource($do);
                if ($contentResource->hasIdAndType()) {
                    $iiifType = $contentResource->type();
                    $bucket = in_array($iiifType, ['Image', 'Video', 'Sound', 'Text', 'Model'])
                        ? $iiifType
                        : 'other';
                    $iiifTypes[$bucket][$doId] = [
                        'id' => $doId,
                        'resource' => $do,
                        'content' => $contentResource,
                    ];
                } else {
                    $iiifTypes['invalid'][$doId] = [
                        'id' => $doId,
                        'resource' => $do,
                        'content' => $contentResource,
                    ];
                }
            }
            unset($linkedDos);
        }

        // TODO Manage distinction between supplementing and rendering, mainly for text (transcription and/or pdf? Via linked properties?
        // TODO Manage 3D that may uses multiple files.
        // TODO Manage pdf, that are a Text, but not displayable as iiif.

        // Canvas manages only image, audio and video: it requires size and/or
        // duration.
        // Priorities are Model, Video, Sound, Image and Text.
        // Model has prioritary because when an item is a model, there are
        // multiple files, including texture images, not to be displayed.
        // Video and Sound are prioritary on images, because they indicate an
        // audiovisual document like a movie or a podcast with a cover image.
        if ($iiifTypes['Model']) {
            // TODO Same issue for Model than for Text?
            // $canvasRenderings = $iiifTypes['Model'];
            $canvasPaintings = $iiifTypes['Model'];
            $iiifTypes['Model'] = [];
            // When an item is a model, images are skipped.
            $iiifTypes['Image'] = [];
        } elseif ($iiifTypes['Video']) {
            $canvasPaintings = $iiifTypes['Video'];
            $iiifTypes['Video'] = [];
        } elseif ($iiifTypes['Sound']) {
            $canvasPaintings = $iiifTypes['Sound'];
            $iiifTypes['Sound'] = [];
        } elseif ($iiifTypes['Image']) {
            $canvasPaintings = $iiifTypes['Image'];
            $iiifTypes['Image'] = [];
        } elseif ($iiifTypes['Text']) {
            // For pdf and other texts, Iiif says no painting, but manifest
            // rendering, but UV doesn't display it. Mirador doesn't manage them
            // anyway.
            // TODO The solution is to manage pdf as a list of images via the image server! And to make it type Image? And to add textual content.
            $canvasPaintings = $iiifTypes['Text'];
            // $canvasRenderings = $iiifTypes['Text'];
            // $manifestRendering = $iiifTypes['Text'];
            $iiifTypes['Text'] = [];
        }

        // The subtitles of a video or a sound are annotations of its canvas.
        $canvasSubtitles = [];
        if ($canvasPaintings && in_array(reset($canvasPaintings)['content']->type(), ['Video', 'Sound'], true)) {
            foreach (['Text', 'Dataset', 'other'] as $bucket) {
                foreach ($iiifTypes[$bucket] as $mediaId => $iiifType) {
                    if ($iiifType['content']->format() === 'text/vtt') {
                        $canvasSubtitles[$mediaId] = $iiifType;
                        $canvasSubtitles[$mediaId]['language'] = $this->subtitleLanguage($iiifType['resource']);
                        unset($iiifTypes[$bucket][$mediaId]);
                    }
                }
            }
        }

        // All other files are downloadable.
        $manifestRenderings += array_replace(
            $iiifTypes['Image'],
            $iiifTypes['Video'],
            $iiifTypes['Sound'],
            $iiifTypes['Text'],
            $iiifTypes['Dataset'],
            $iiifTypes['Model'],
            $iiifTypes['other']
        );

        // TODO Manage dataset cleanerly.
        foreach ($iiifTypes['other'] as $mediaId => $iiifType) {
            $contentResource = $iiifType['content'];
            if ($contentResource->type() === 'Dataset'
                && $contentResource->format() === 'application/alto+xml'
            ) {
                unset($iiifTypes['other'][$mediaId]);
                unset($manifestRenderings[$mediaId]);
                $canvasSeeAlso[$mediaId]['content'] = $contentResource;
            }
        }

        // Second loop to store the category.
        foreach (array_keys($this->mediaInfos) as $mediaId) {
            if (isset($canvasPaintings[$mediaId])) {
                $this->mediaInfos[$mediaId] = $canvasPaintings[$mediaId];
                $this->mediaInfos[$mediaId]['on'] = 'Canvas';
                $this->mediaInfos[$mediaId]['key'] = 'annotation';
                $this->mediaInfos[$mediaId]['motivation'] = 'painting';
            } elseif (isset($canvasSubtitles[$mediaId])) {
                $this->mediaInfos[$mediaId] = $canvasSubtitles[$mediaId];
                $this->mediaInfos[$mediaId]['on'] = 'Canvas';
                $this->mediaInfos[$mediaId]['key'] = 'subtitles';
                $this->mediaInfos[$mediaId]['motivation'] = 'supplementing';
            } elseif (isset($canvasSupplementings[$mediaId])) {
                $this->mediaInfos[$mediaId] = $canvasSupplementings[$mediaId];
                $this->mediaInfos[$mediaId]['on'] = 'Canvas';
                $this->mediaInfos[$mediaId]['key'] = 'annotation';
                $this->mediaInfos[$mediaId]['motivation'] = 'supplementing';
            } elseif (isset($canvasRenderings[$mediaId])) {
                $this->mediaInfos[$mediaId] = $canvasRenderings[$mediaId];
                $this->mediaInfos[$mediaId]['on'] = 'Canvas';
                $this->mediaInfos[$mediaId]['key'] = 'rendering';
                $this->mediaInfos[$mediaId]['motivation'] = null;
            } elseif (isset($canvasSeeAlso[$mediaId])) {
                $this->mediaInfos[$mediaId] = $canvasSeeAlso[$mediaId];
                $this->mediaInfos[$mediaId]['on'] = 'Canvas';
                $this->mediaInfos[$mediaId]['key'] = 'seeAlso';
                $this->mediaInfos[$mediaId]['motivation'] = null;
            } elseif (isset($manifestRenderings[$mediaId])) {
                $this->mediaInfos[$mediaId] = $manifestRenderings[$mediaId];
                $this->mediaInfos[$mediaId]['on'] = 'Manifest';
                $this->mediaInfos[$mediaId]['key'] = 'rendering';
                $this->mediaInfos[$mediaId]['motivation'] = null;
            }
        }

        // Prepare mapping between media and canvas index one time and store it.
        $indexes = [];
        foreach ($mediaIds as $mediaId) {
            $mediaInfo = $this->mediaInfos[$mediaId];
            if ($mediaInfo === null) {
                $this->mediaInfos[$mediaId] = [];
            } else {
                $index = ($this->mediaInfos[$mediaId]['on'] ?? '')
                    . '-' . ($this->mediaInfos[$mediaId]['key'] ?? '')
                    . '-' . ($this->mediaInfos[$mediaId]['motivation'] ?? '');
                if (empty($indexes[$index])) {
                    $indexes[$index] = 0;
                }
                $this->mediaInfos[$mediaId]['index'] = ++$indexes[$index];
                // The copy of indexes allows to use array_column() without mix.
                if ($index === 'Canvas-annotation-painting') {
                    $this->mediaInfos[$mediaId]['painting'] = $this->mediaInfos[$mediaId]['index'];
                } elseif ($index === 'Canvas-annotation-supplementing') {
                    $this->mediaInfos[$mediaId]['supplementing'] = $this->mediaInfos[$mediaId]['index'];
                }
            }
        }

        return $this;
    }

    /**
     * Categorize extra files to prepare and include them only once in manifest.
     *
     * For now only the alto files created by the module IiifSearch are managed.
     */
    private function prepareExtraFilesInfoList(): self
    {
        if ($this->type !== 'Manifest') {
            return $this;
        }

        // The module create a single xml alto for all pages of a pdf.
        $this->extraFiles['alto'] = [];

        $filename = $this->resource->id() . '.alto.xml';
        $filepath = $this->basePath . '/alto/' . $filename;
        if (file_exists($filepath)) {
            $this->extraFiles['alto'][$this->resource->id()] = $filepath;
        }

        return $this;
    }

    /**
     * Prepare a single media info.
     */
    private function prepareMediaInfoSingle(AbstractResourceEntityRepresentation $media): self
    {
        $mediaId = $media->id();

        $contentResource = new ContentResource();
        $contentResource->setResource($media);
        if ($contentResource->hasIdAndType()) {
            $iiifType = $contentResource->type();
            $this->mediaInfosSingle[$mediaId]['id'] = $mediaId;
            $this->mediaInfosSingle[$mediaId]['resource'] = $media;
            $this->mediaInfosSingle[$mediaId]['content'] = $contentResource;
            $this->mediaInfosSingle[$mediaId]['on'] = 'Canvas';
            if (in_array($iiifType, ['Image', 'Video', 'Sound', 'Text', 'Model'])) {
                $this->mediaInfosSingle[$mediaId]['key'] = 'annotation';
                $this->mediaInfosSingle[$mediaId]['motivation'] = 'painting';
            } else {
                $this->mediaInfosSingle[$mediaId]['key'] = null;
                $this->mediaInfosSingle[$mediaId]['motivation'] = null;
            }
        } else {
            // Cannot be a canvas.
            $this->mediaInfosSingle[$mediaId] = null;
        }

        return $this;
    }

    /**
     * Get the language of subtitles from the metadata, else from the filename,
     * like "video_fr.vtt".
     */
    private function subtitleLanguage(AbstractResourceEntityRepresentation $subtitle): ?string
    {
        $language = (string) $subtitle->value('dcterms:language');
        if ($language !== '') {
            return $language;
        }
        return preg_match('~[._-]([a-z]{2,3}(?:-[a-z0-9]{2,8})?)\.vtt$~i', (string) $subtitle->source(), $matches)
            ? $matches[1]
            : null;
    }
}
