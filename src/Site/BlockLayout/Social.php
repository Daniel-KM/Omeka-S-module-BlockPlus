<?php declare(strict_types=1);

namespace BlockPlus\Site\BlockLayout;

use BlockPlus\Stdlib\BlueskyFeed;
use BlockPlus\Stdlib\MastodonFeed;
use BlockPlus\Stdlib\TwitterMirror;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\SitePageBlockRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Entity\SitePageBlock;
use Omeka\Site\BlockLayout\AbstractBlockLayout;
use Omeka\Site\BlockLayout\TemplateableBlockLayoutInterface;
use Omeka\Stdlib\ErrorStore;

/**
 * Display the last messages of accounts on Bluesky, the Fediverse or Twitter.
 *
 * The network is detected from the format of the account. The messages of all
 * accounts are merged and sorted by date.
 *
 * The messages are cached in a file by account, so each network is requested
 * once an hour at most. When it is not available, the cached messages are used
 * and the network is requested again ten minutes later only, so the display of
 * the page is not slowed down.
 */
class Social extends AbstractBlockLayout implements TemplateableBlockLayoutInterface
{
    /**
     * Duration of the cache in seconds.
     */
    const CACHE_TTL = 3600;

    /**
     * Delay in seconds before a new request when the network was unavailable.
     */
    const FAILURE_TTL = 600;

    /**
     * The default partial view script.
     */
    const PARTIAL_NAME = 'common/block-layout/social';

    /**
     * Keys of the block data.
     */
    const DATA_KEYS = ['accounts', 'limit', 'reposts', 'replies'];

    /**
     * Prefixes to set the network of an account explicitly.
     */
    const PREFIXES = [
        'bluesky' => 'bluesky',
        'bsky' => 'bluesky',
        'fediverse' => 'mastodon',
        'mastodon' => 'mastodon',
        'twitter' => 'twitter',
        'x' => 'twitter',
    ];

    public function getLabel()
    {
        return 'Social networks'; // @translate
    }

    /**
     * Get the network and the identifier of an account.
     *
     * The account may be prefixed by the network, for example "bluesky:", else
     * the network is detected: "@name@server" or "https://server/@name" for the
     * Fediverse, a domain name or a did for Bluesky, a simple name for Twitter.
     *
     * @return array|null The network and the identifier of the account.
     */
    public static function detectAccount(string $account): ?array
    {
        $account = trim($account);
        if (preg_match('~^([a-z]+):(?!//)(.+)$~i', $account, $matches)
            && isset(self::PREFIXES[strtolower($matches[1])])
        ) {
            $network = self::PREFIXES[strtolower($matches[1])];
            $normalized = self::normalizeAccount($network, $matches[2]);
            return $normalized === '' ? null : [$network, $normalized];
        }

        if (preg_match('~^https?://(?:www\.|mobile\.)?(?:twitter|x)\.com/~i', $account)) {
            $network = 'twitter';
        } elseif (preg_match('~^https?://bsky\.app/~i', $account)) {
            $network = 'bluesky';
        } elseif (preg_match('~^https?://[^/]+/@~', $account) || strpos(ltrim($account, '@'), '@') !== false) {
            $network = 'mastodon';
        } elseif (preg_match('~^https?://~', $account)) {
            // Another url is a mirror site of Twitter.
            $network = 'twitter';
        } elseif (strpos($account, '.') !== false || stripos($account, 'did:') === 0) {
            $network = 'bluesky';
        } else {
            $network = 'twitter';
        }
        $normalized = self::normalizeAccount($network, $account);
        return $normalized === '' ? null : [$network, $normalized];
    }

    protected static function normalizeAccount(string $network, string $account): string
    {
        switch ($network) {
            case 'bluesky':
                return BlueskyFeed::normalizeAccount($account);
            case 'mastodon':
                return MastodonFeed::normalizeAccount($account);
            case 'twitter':
                return TwitterMirror::normalizeAccount($account);
            default:
                return '';
        }
    }

    public function onHydrate(SitePageBlock $block, ErrorStore $errorStore): void
    {
        $data = array_intersect_key($block->getData(), array_flip(self::DATA_KEYS));

        // The accounts are submitted as a text with one account by line.
        $accounts = $data['accounts'] ?? [];
        if (!is_array($accounts)) {
            $accounts = preg_split('~\R~', (string) $accounts);
        }
        $data['accounts'] = [];
        $invalid = [];
        foreach ($accounts as $account) {
            $account = trim((string) $account);
            if ($account === '') {
                continue;
            }
            $detected = self::detectAccount($account);
            if ($detected) {
                // The normalized account is detected without prefix.
                $data['accounts'][] = $detected[1];
            } else {
                $invalid[] = $account;
            }
        }
        $data['accounts'] = array_values(array_unique($data['accounts']));
        $block->setData($data);

        if ($invalid) {
            $errorStore->addError('o:block', new \Common\Stdlib\PsrMessage(
                'These accounts are not valid: {accounts}.', // @translate
                ['accounts' => implode(', ', $invalid)]
            ));
        } elseif (!$data['accounts']) {
            $errorStore->addError('o:block', 'A valid account is required to fetch messages.'); // @translate
        }
    }

    public function form(
        PhpRenderer $view,
        SiteRepresentation $site,
        ?SitePageRepresentation $page = null,
        ?SitePageBlockRepresentation $block = null
    ) {
        // Factory is not used to make rendering simpler.
        $services = $site->getServiceLocator();
        $defaultSettings = $services->get('Config')['blockplus']['block_settings']['social'];
        $data = $block ? ($block->data() ?? []) + $defaultSettings : $defaultSettings;

        $dataForm = [];
        foreach ($data as $key => $value) {
            $dataForm['o:block[__blockIndex__][o:data][' . $key . ']'] = $value;
        }

        $fieldset = $services->get('FormElementManager')->get(\BlockPlus\Form\SocialFieldset::class);
        $fieldset->populateValues($dataForm);

        return $view->formCollection($fieldset, false);
    }

    public function render(PhpRenderer $view, SitePageBlockRepresentation $block, $templateViewScript = null)
    {
        $services = $block->getServiceLocator();
        $options = $this->options($block);

        $accounts = [];
        $messages = [];
        $failed = [];
        foreach ((array) $block->dataValue('accounts', []) as $account) {
            $detected = self::detectAccount((string) $account);
            $result = $detected ? $this->messages($services, $detected[0], $detected[1], $options) : null;
            if (!$result) {
                $failed[] = $account;
                continue;
            }
            $result['account']['network'] = $detected[0];
            $accounts[] = $result['account'];
            foreach ($result['messages'] as $message) {
                $messages[] = $message + ['network' => $detected[0], 'account' => $result['account']];
            }
        }

        if ($failed) {
            $services->get('Omeka\Logger')->warn(
                'The block social for page "{page_slug}" in site "{site_slug}" cannot get messages of {accounts}.', // @translate
                ['page_slug' => $block->page()->slug(), 'site_slug' => $block->page()->site()->slug(), 'accounts' => implode(', ', $failed)]
            );
        }
        if (!$accounts) {
            return '';
        }

        // The most recent messages first.
        usort($messages, fn ($a, $b) => ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0));
        if ($options['limit'] > 0) {
            $messages = array_slice($messages, 0, $options['limit']);
        }

        return $view->partial($templateViewScript ?: self::PARTIAL_NAME, [
            'block' => $block,
            'accounts' => $accounts,
            // The first account is kept for the templates of the previous
            // blocks Bluesky, Mastodon and Twitter.
            'account' => reset($accounts),
            'messages' => $messages,
        ]);
    }

    public function getFulltextText(PhpRenderer $view, SitePageBlockRepresentation $block)
    {
        // The messages change, so they are not indexed.
        return '';
    }

    /**
     * Get the account and messages from the cache or from the network.
     */
    public function messages(ServiceLocatorInterface $services, string $network, string $account, array $options): ?array
    {
        $account = self::normalizeAccount($network, $account);
        if ($account === '') {
            return null;
        }

        $cacheFile = $this->cacheFile($services, $network, $account, $options);
        $cache = is_readable($cacheFile)
            ? json_decode((string) file_get_contents($cacheFile), true)
            : null;
        $hasMessages = is_array($cache) && isset($cache['messages']);
        if (is_array($cache)
            && (($cache['fetched'] ?? 0) + self::CACHE_TTL > time()
                || ($cache['failed'] ?? 0) + self::FAILURE_TTL > time())
        ) {
            return $hasMessages ? $cache : null;
        }

        $result = $this->fetch($services, $network, $account, $options);
        if (!$result) {
            // Store the failure, so the network is not requested for each
            // display, and keep the previous messages.
            $cache = is_array($cache) ? $cache : [];
            $cache['failed'] = time();
            $this->writeCache($cacheFile, $cache);
            return $hasMessages ? $cache : null;
        }

        $result['fetched'] = time();
        $this->writeCache($cacheFile, $result);
        return $result;
    }

    /**
     * Fetch the account and its last messages from the network.
     *
     * @see \BlockPlus\Stdlib\AbstractSocialFeed
     */
    protected function fetch(ServiceLocatorInterface $services, string $network, string $account, array $options): ?array
    {
        $httpClient = $services->get('Omeka\HttpClient');
        switch ($network) {
            case 'bluesky':
                return (new BlueskyFeed($httpClient))->fetch($account, $options);
            case 'mastodon':
                return (new MastodonFeed($httpClient))->fetch($account, $options);
            case 'twitter':
                $mirrors = $services->get('Omeka\Settings')->get('blockplus_twitter_mirrors')
                    ?: $services->get('Config')['blockplus']['settings']['blockplus_twitter_mirrors'];
                return (new TwitterMirror($httpClient))->fetch($account, (array) $mirrors, [
                    'limit' => $options['limit'],
                    'retweet' => $options['reposts'],
                    'replies' => $options['replies'],
                ]);
            default:
                return null;
        }
    }

    protected function options(SitePageBlockRepresentation $block): array
    {
        return [
            'limit' => (int) $block->dataValue('limit', 1),
            'reposts' => (bool) $block->dataValue('reposts', false),
            'replies' => (bool) $block->dataValue('replies', false),
        ];
    }

    protected function cacheFile(ServiceLocatorInterface $services, string $network, string $account, array $options): string
    {
        $basePath = $services->get('Config')['file_store']['local']['base_path'] ?: (OMEKA_PATH . '/files');
        return $basePath . '/cache/blockplus/' . $network . '-' . md5(mb_strtolower($account) . serialize($options)) . '.json';
    }

    /**
     * Write the cache atomically, so a reader never gets a partial file.
     */
    protected function writeCache(string $cacheFile, array $result): void
    {
        $dir = dirname($cacheFile);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $tempFile = $cacheFile . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tempFile, json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false
            || !@rename($tempFile, $cacheFile)
        ) {
            @unlink($tempFile);
        }
    }
}
