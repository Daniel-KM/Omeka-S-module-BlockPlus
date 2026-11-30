<?php declare(strict_types=1);

namespace BlockPlus\Site\BlockLayout;

use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\SitePageBlockRepresentation;

trait FulltextTrait
{
    /**
     * Get the text of the rendered block for the full text search.
     *
     * The block may be rendered outside of the site, for example in a job or in
     * an admin request, so the site of the page is set for the site settings,
     * the current site and the route, then restored. An error is skipped, so
     * the indexing is not stopped.
     */
    protected function renderFulltext(PhpRenderer $view, SitePageBlockRepresentation $block): string
    {
        $site = $block->page()->site();
        $services = $block->getServiceLocator();
        $siteSettings = $services->get('Omeka\Settings\Site');
        $currentSite = $services->get('ControllerPluginManager')->get('currentSite');
        $routeMatch = $services->get('Omeka\Status')->getRouteMatch();

        $previousTargetId = (fn () => $this->targetId)->call($siteSettings);
        $previousSite = $currentSite();
        $previousSiteSlug = $routeMatch ? $routeMatch->getParam('site-slug') : null;

        $siteSettings->setTargetId($site->id());
        $currentSite->setSite($site);
        if ($routeMatch) {
            $routeMatch->setParam('site-slug', $site->slug());
        }

        try {
            return strip_tags((string) $this->render($view, $block));
        } catch (\Throwable $e) {
            return '';
        } finally {
            $siteSettings->setTargetId($previousTargetId);
            (fn () => $this->site = $previousSite)->call($currentSite);
            if ($routeMatch) {
                $routeMatch->setParam('site-slug', $previousSiteSlug);
            }
        }
    }
}
