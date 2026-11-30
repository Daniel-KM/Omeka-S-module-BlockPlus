<?php declare(strict_types=1);

namespace BlockPlusTest\Media;

use BlockPlus\Media\FileRenderer\VideoRenderer;
use CommonTest\AbstractHttpControllerTestCase;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\MediaRepresentation;

/**
 * The WebVTT files of the item are appended as subtitles of the video.
 */
class VideoRendererTest extends AbstractHttpControllerTestCase
{
    public function testVideoRendererIsRegistered(): void
    {
        $services = $this->getApplicationServiceLocator();
        $manager = $services->get('Omeka\Media\FileRenderer\Manager');
        $module = $services->get('Omeka\ModuleManager')->getModule('DerivativeMedia');
        if ($module && $module->getState() === \Omeka\Module\Manager::STATE_ACTIVE) {
            $this->markTestSkipped('The module DerivativeMedia overrides the video renderer.');
        }
        $this->assertInstanceOf(VideoRenderer::class, $manager->get('video'));
    }

    public function testVideoTracks(): void
    {
        $video = $this->createMedia('video/mp4', 'video.mp4', '', 'http://localhost/files/original/video.mp4');
        $item = $this->createMock(ItemRepresentation::class);
        $item->method('media')->willReturn([
            $video,
            $this->createMedia('text/vtt', 'BUAVI250019_fr.vtt', '', 'http://localhost/files/original/fr.vtt'),
            $this->createMedia('text/vtt', 'subtitles.vtt', 'en', 'http://localhost/files/original/en.vtt'),
        ]);
        $video->method('item')->willReturn($item);

        $html = html_entity_decode($this->render($video), ENT_QUOTES | ENT_HTML5);

        $this->assertMatchesRegularExpression('~^<video [^>]*><track kind="subtitles" src="http://localhost/files/original/fr\.vtt" srclang="fr" label="[^"]+"~', $html);
        $this->assertMatchesRegularExpression('~<track kind="subtitles" src="http://localhost/files/original/en\.vtt" srclang="en" label="[^"]+"~', $html);
        $this->assertSame(2, substr_count($html, '<track '));
        $this->assertStringContainsString('src="http://localhost/files/original/video.mp4"', $html);
    }

    /**
     * A SubRip file, not supported by the browsers, is converted into WebVTT.
     */
    public function testSubRipIsConvertedIntoWebVtt(): void
    {
        $basePath = sys_get_temp_dir() . '/blockplus_test_' . bin2hex(random_bytes(4));
        mkdir($basePath . '/original', 0775, true);
        file_put_contents($basePath . '/original/de.srt', "\xEF\xBB\xBF1\r\n00:00:01,000 --> 00:00:02,500\r\nHallo\r\n");
        $store = new \Omeka\File\Store\Local($basePath, 'http://localhost/files', new \Laminas\Log\Logger(['writers' => [['name' => 'noop']]]));
        $locator = new \Laminas\ServiceManager\ServiceManager(['services' => ['Omeka\File\Store' => $store]]);

        $video = $this->createMedia('video/mp4', 'video.mp4', '', 'http://localhost/files/original/video.mp4');
        $subrip = $this->createMedia('application/x-subrip', 'video_de.srt', '', 'http://localhost/files/original/de.srt');
        $subrip->method('getServiceLocator')->willReturn($locator);
        $item = $this->createMock(ItemRepresentation::class);
        $item->method('media')->willReturn([$video, $subrip]);
        $video->method('item')->willReturn($item);

        try {
            $html = html_entity_decode($this->render($video), ENT_QUOTES | ENT_HTML5);
        } finally {
            unlink($basePath . '/original/de.srt');
            rmdir($basePath . '/original');
            rmdir($basePath);
        }

        $this->assertMatchesRegularExpression('~<track kind="subtitles" src="data:text/vtt;charset=utf-8;base64,([^"]+)" srclang="de"~', $html);
        preg_match('~base64,([^"]+)"~', $html, $matches);
        $this->assertSame("WEBVTT\n\n1\n00:00:01.000 --> 00:00:02.500\nHallo\n", base64_decode($matches[1]));
    }

    public function testVideoWithoutSubtitlesIsTheCoreOne(): void
    {
        $video = $this->createMedia('video/mp4', 'video.mp4', '', 'http://localhost/files/original/video.mp4');
        $core = (new \Omeka\Media\FileRenderer\VideoRenderer())->render($this->view(), $video);
        $this->assertSame($core, $this->render($video));
    }

    protected function createMedia(string $mediaType, string $source, string $language, string $url): MediaRepresentation
    {
        $media = $this->createMock(MediaRepresentation::class);
        $media->method('mediaType')->willReturn($mediaType);
        $media->method('hasOriginal')->willReturn(true);
        $media->method('originalUrl')->willReturn($url);
        $media->method('filename')->willReturn(basename($url));
        $media->method('source')->willReturn($source);
        $media->method('displayTitle')->willReturn($source);
        $media->method('value')->willReturn($language === '' ? null : $language);
        return $media;
    }

    protected function view(): \Laminas\View\Renderer\PhpRenderer
    {
        return $this->getApplicationServiceLocator()->get('ViewRenderer');
    }

    protected function render(MediaRepresentation $media): string
    {
        return (new VideoRenderer())->render($this->view(), $media);
    }
}
