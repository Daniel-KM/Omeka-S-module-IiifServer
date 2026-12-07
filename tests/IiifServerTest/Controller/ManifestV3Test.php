<?php declare(strict_types=1);

namespace IiifServerTest\Controller;

class ManifestV3Test extends IiifServerControllerTestCase
{
    public function testManifestV3EmptyItem(): void
    {
        $item = $this->createItem();
        $this->dispatch('/iiif/3/' . $item->id() . '/manifest');
        $this->assertResponseStatusCode(200);
        $json = json_decode($this->getResponse()->getContent(), true);
        $this->assertIsArray($json);
        $this->assertArrayHasKey('@context', $json);
        $context = is_array($json['@context']) ? implode(' ', $json['@context']) : $json['@context'];
        $this->assertStringContainsString('presentation/3', $context);
        $this->assertSame('Manifest', $json['type']);
    }

    public function testManifestV3ItemWithMetadata(): void
    {
        $item = $this->createItemWithMetadata('My Title', 'My Description', 'An Author');
        $this->dispatch('/iiif/3/' . $item->id() . '/manifest');
        $this->assertResponseStatusCode(200);
        $json = json_decode($this->getResponse()->getContent(), true);
        $this->assertArrayHasKey('label', $json);
        $this->assertArrayHasKey('metadata', $json);
        $this->assertArrayHasKey('summary', $json);
    }

    public function testManifestV3ItemWithHtmlMedia(): void
    {
        $item = $this->createItemWithHtmlMedia('Item with one media', 1);
        $this->dispatch('/iiif/3/' . $item->id() . '/manifest');
        $this->assertResponseStatusCode(200);
        $json = json_decode($this->getResponse()->getContent(), true);
        $this->assertIsArray($json);
        // HTML media may or may not produce canvases depending on IIIF type
        // support. Verify the manifest is valid regardless.
        $this->assertSame('Manifest', $json['type']);
    }

    public function testManifestV3ItemWithMultipleMedia(): void
    {
        $item = $this->createItemWithHtmlMedia('Item with multiple media', 3);
        $this->dispatch('/iiif/3/' . $item->id() . '/manifest');
        $this->assertResponseStatusCode(200);
        $json = json_decode($this->getResponse()->getContent(), true);
        $this->assertIsArray($json);
        $this->assertSame('Manifest', $json['type']);
    }

    public function testManifestV3HasRequiredProperties(): void
    {
        $item = $this->createItemWithMetadata();
        $this->dispatch('/iiif/3/' . $item->id() . '/manifest');
        $json = json_decode($this->getResponse()->getContent(), true);
        $this->assertArrayHasKey('id', $json);
        $this->assertArrayHasKey('type', $json);
        $this->assertArrayHasKey('label', $json);
        $this->assertSame('Manifest', $json['type']);
    }

    public function testManifestV3ContentType(): void
    {
        $item = $this->createItem();
        $this->dispatch('/iiif/3/' . $item->id() . '/manifest');
        $contentType = $this->getResponse()->getHeaders()->get('Content-Type')->getFieldValue();
        $this->assertStringContainsString('json', $contentType);
    }

    /**
     * The WebVTT files of a video are annotations of its canvas and files to
     * download.
     */
    public function testManifestV3VideoWithSubtitles(): void
    {
        $item = $this->createItem();
        $this->addFileMedia($item->id(), [
            ['film.mp4', 'video/mp4', 'mp4'],
            ['film_fr.vtt', 'text/vtt', 'vtt'],
            ['notes.vtt', 'text/vtt', 'vtt'],
        ]);

        $this->dispatch('/iiif/3/' . $item->id() . '/manifest');
        $this->assertResponseStatusCode(200);
        $json = json_decode($this->getResponse()->getContent(), true);

        $this->assertCount(1, $json['items']);
        $canvas = $json['items'][0];
        $this->assertCount(1, $canvas['annotations']);
        $page = $canvas['annotations'][0];
        $this->assertSame('AnnotationPage', $page['type']);
        $this->assertCount(2, $page['items']);
        foreach ($page['items'] as $annotation) {
            $this->assertSame('supplementing', $annotation['motivation']);
            $this->assertSame($canvas['id'], $annotation['target']);
            $this->assertSame('text/vtt', $annotation['body']['format']);
        }
        $this->assertSame('fr', $page['items'][0]['body']['language']);
        $this->assertArrayNotHasKey('language', $page['items'][1]['body']);

        // The subtitles are available to download too.
        $renderings = array_values(array_filter($json['rendering'] ?? [], fn ($v) => ($v['format'] ?? null) === 'text/vtt'));
        $this->assertCount(2, $renderings);
        $this->assertSame($page['items'][0]['body']['id'], $renderings[0]['id']);
        $this->assertStringEndsWith('(fr)', $renderings[0]['label']['none'][0]);
    }

    /**
     * Add file media directly, without file, to avoid the ingestion.
     */
    protected function addFileMedia(int $itemId, array $files): void
    {
        $entityManager = $this->getApplicationServiceLocator()->get('Omeka\EntityManager');
        $itemEntity = $entityManager->find(\Omeka\Entity\Item::class, $itemId);
        foreach ($files as $position => [$source, $mediaType, $extension]) {
            $media = new \Omeka\Entity\Media();
            $media->setItem($itemEntity);
            $media->setIngester('upload');
            $media->setRenderer('file');
            $media->setSource($source);
            $media->setStorageId(bin2hex(random_bytes(10)));
            $media->setExtension($extension);
            $media->setMediaType($mediaType);
            $media->setHasOriginal(true);
            $media->setHasThumbnails(false);
            $media->setIsPublic(true);
            $media->setPosition($position + 1);
            $media->setCreated(new \DateTime('now'));
            $itemEntity->getMedia()->add($media);
        }
        $entityManager->flush();
    }
}
