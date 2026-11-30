<?php declare(strict_types=1);

namespace BlockPlus\Media\FileRenderer;

use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\MediaRepresentation;

/**
 * Append the subtitles of the item to the video of the core.
 *
 * Module DerivativeMedia, loaded after this module, overrides it with the same
 * subtitles.
 */
class VideoRenderer extends \Omeka\Media\FileRenderer\VideoRenderer
{
    public function render(PhpRenderer $view, MediaRepresentation $media, array $options = [])
    {
        $html = parent::render($view, $media, $options);
        $tracks = $this->tracks($view, $media);
        return $tracks === ''
            ? $html
            : preg_replace('~<video[^>]*>~', '$0' . strtr($tracks, ['\\' => '\\\\', '$' => '\\$']), $html, 1);
    }

    /**
     * Max size of a SubRip file converted into WebVTT inside the page.
     */
    const MAX_SIZE_SUBRIP = 1048576;

    /**
     * Get the subtitles of the video: the WebVTT and SubRip files of the item.
     */
    protected function tracks(PhpRenderer $view, MediaRepresentation $media): string
    {
        $item = $media->item();
        if (!$item) {
            return '';
        }

        $escapeAttr = $view->plugin('escapeHtmlAttr');
        $locale = (string) $view->lang();
        $hasDefault = false;
        $tracks = '';
        foreach ($item->media() as $subtitle) {
            $src = $this->subtitleSrc($subtitle);
            if ($src === null) {
                continue;
            }
            $language = $this->subtitleLanguage($subtitle);
            $label = $language && extension_loaded('intl')
                ? \Locale::getDisplayLanguage($language, $locale)
                : ($language ?: $subtitle->displayTitle());
            $isDefault = !$hasDefault
                && $language
                && strtok(strtolower($language), '-_') === strtok(strtolower($locale), '-_');
            $hasDefault = $hasDefault || $isDefault;
            $tracks .= sprintf('<track kind="subtitles" src="%1$s"%2$s label="%3$s"%4$s/>',
                $escapeAttr($src),
                $language ? sprintf(' srclang="%s"', $escapeAttr($language)) : '',
                $escapeAttr(mb_convert_case((string) $label, MB_CASE_TITLE)),
                $isDefault ? ' default="default"' : ''
            );
        }
        return $tracks;
    }

    /**
     * Get the language of subtitles from the metadata, else from the filename,
     * like "video_fr.vtt".
     */
    protected function subtitleLanguage(MediaRepresentation $subtitle): ?string
    {
        $language = (string) $subtitle->value('dcterms:language');
        if ($language !== '') {
            return $language;
        }
        return preg_match('~[._-]([a-z]{2,3}(?:-[a-z0-9]{2,8})?)\.(?:vtt|srt)$~i', (string) $subtitle->source(), $matches)
            ? $matches[1]
            : null;
    }

    /**
     * Get the url of subtitles, or a WebVTT data uri for a SubRip file, that
     * the browsers do not support.
     */
    protected function subtitleSrc(MediaRepresentation $subtitle): ?string
    {
        if (!$subtitle->hasOriginal()) {
            return null;
        }
        $mediaType = $subtitle->mediaType();
        if ($mediaType === 'text/vtt') {
            return $subtitle->originalUrl();
        }
        if ($mediaType !== 'application/x-subrip') {
            return null;
        }

        // The file is read directly only from the local store.
        $store = $subtitle->getServiceLocator()->get('Omeka\File\Store');
        if (!$store instanceof \Omeka\File\Store\Local) {
            return null;
        }
        $filepath = $store->getLocalPath('original/' . $subtitle->filename());
        if (!is_readable($filepath) || filesize($filepath) > self::MAX_SIZE_SUBRIP) {
            return null;
        }
        $content = (string) file_get_contents($filepath);
        $content = preg_replace('~^\xEF\xBB\xBF~', '', $content);
        $content = strtr($content, ["\r\n" => "\n", "\r" => "\n"]);
        // WebVTT uses a dot before the milliseconds of the timings.
        $content = preg_replace('~(\d{2}:\d{2}:\d{2}),(\d{3})~', '$1.$2', $content);
        return 'data:text/vtt;charset=utf-8;base64,' . base64_encode("WEBVTT\n\n" . $content);
    }
}
