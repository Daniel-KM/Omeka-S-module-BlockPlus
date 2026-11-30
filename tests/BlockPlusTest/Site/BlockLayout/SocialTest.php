<?php declare(strict_types=1);

namespace BlockPlusTest\Site\BlockLayout;

use BlockPlus\Site\BlockLayout\Social;
use BlockPlusTest\BlockPlusTestTrait;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Block Social, that merges the previous blocks Bluesky, Mastodon and Twitter.
 */
class SocialTest extends AbstractHttpControllerTestCase
{
    use BlockPlusTestTrait;

    protected array $cacheFiles = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
    }

    public function tearDown(): void
    {
        foreach ($this->cacheFiles as $file) {
            @unlink($file);
        }
        $this->getServiceLocator()->get('Omeka\Settings')->delete('blockplus_twitter_mirrors');
        $this->cleanupResources();
        parent::tearDown();
    }

    protected function blockRow(int $pageId): array
    {
        $row = $this->getServiceLocator()->get('Omeka\Connection')
            ->fetchAssociative('SELECT `layout`, `data` FROM `site_page_block` WHERE `page_id` = ?', [$pageId]);
        return ['layout' => $row['layout'], 'data' => json_decode((string) $row['data'], true)];
    }

    /**
     * Prepare a fresh cache, so the network is not requested.
     */
    protected function cache(string $network, string $account, string $fullname, array $messages, array $options): string
    {
        $services = $this->getServiceLocator();
        $method = new \ReflectionMethod(Social::class, 'cacheFile');
        $method->setAccessible(true);
        $cacheFile = $method->invoke(new Social(), $services, $network, $account, $options);
        $this->cacheFiles[] = $cacheFile;
        @mkdir(dirname($cacheFile), 0775, true);
        $url = 'https://example.org/' . $network;
        file_put_contents($cacheFile, json_encode([
            'account' => ['id' => $account, 'name' => $account, 'fullname' => $fullname, 'url' => $url],
            'messages' => array_map(fn ($id, $date) => [
                'id' => $id,
                'url' => $url . '/' . $id,
                'created_at' => $date,
                'timestamp' => strtotime($date),
                'content' => '<p>Message ' . $id . '</p>',
                'author' => $account,
                'author_url' => $url,
                'is_retweet' => false,
                'is_reply' => false,
                'is_pinned' => false,
            ], array_keys($messages), $messages),
            'fetched' => time(),
        ]));
        return $cacheFile;
    }

    public function accountProvider(): array
    {
        return [
            'bluesky handle' => ['psl-univ.bsky.social', ['bluesky', 'psl-univ.bsky.social']],
            'bluesky url' => ['https://bsky.app/profile/PSL-Univ.bsky.social', ['bluesky', 'psl-univ.bsky.social']],
            'bluesky custom domain' => ['@univ.fr', ['bluesky', 'univ.fr']],
            'bluesky did' => ['did:plc:abc123', ['bluesky', 'did:plc:abc123']],
            'fediverse' => ['@Gargron@mastodon.social', ['mastodon', 'gargron@mastodon.social']],
            'fediverse url' => ['https://mastodon.social/@Gargron', ['mastodon', 'gargron@mastodon.social']],
            'twitter' => ['@psl_univ', ['twitter', 'psl_univ']],
            'twitter url' => ['https://x.com/psl_univ', ['twitter', 'psl_univ']],
            'twitter mirror url' => ['https://nitter.net/psl_univ', ['twitter', 'psl_univ']],
            'prefix bluesky' => ['bluesky:psl-univ.bsky.social', ['bluesky', 'psl-univ.bsky.social']],
            'prefix fediverse' => ['fediverse:https://mastodon.social/@Gargron', ['mastodon', 'gargron@mastodon.social']],
            'prefix x' => ['X:psl_univ', ['twitter', 'psl_univ']],
            'invalid' => ['not an account', null],
            'invalid with prefix' => ['x:not.an.account', null],
        ];
    }

    /**
     * @dataProvider accountProvider
     */
    public function testDetectAccount(string $account, ?array $expected): void
    {
        $this->assertSame($expected, Social::detectAccount($account));
    }

    public function testHydrateKeepsOnlyTheOptionsAndNormalizesTheAccounts(): void
    {
        $site = $this->createSite('test-social-hydrate', 'Test social');
        $page = $this->createPage($site->id(), 'social', 'Social', [
            $this->createBlockData('social', [
                'accounts' => "https://bsky.app/profile/PSL-Univ.bsky.social\n\n@Gargron@mastodon.social\r\nhttps://x.com/psl_univ\npsl_univ",
                'limit' => '2',
                'reposts' => '1',
                'replies' => '0',
                'other' => 'x',
            ]),
        ]);
        $this->assertSame([
            'layout' => 'social',
            'data' => [
                'accounts' => ['psl-univ.bsky.social', 'gargron@mastodon.social', 'psl_univ'],
                'limit' => '2',
                'reposts' => '1',
                'replies' => '0',
            ],
        ], $this->blockRow($page->id()));
    }

    public function testHydrateRequiresValidAccounts(): void
    {
        $site = $this->createSite('test-social-invalid', 'Test social');
        $this->expectException(\Omeka\Api\Exception\ValidationException::class);
        $this->createPage($site->id(), 'social', 'Social', [
            $this->createBlockData('social', ['accounts' => "psl_univ\nnot an account"]),
        ]);
    }

    public function testHydrateRequiresAnAccount(): void
    {
        $site = $this->createSite('test-social-empty', 'Test social');
        $this->expectException(\Omeka\Api\Exception\ValidationException::class);
        $this->createPage($site->id(), 'social', 'Social', [
            $this->createBlockData('social', ['accounts' => '']),
        ]);
    }

    public function testRenderMergesTheMessagesByDate(): void
    {
        $services = $this->getServiceLocator();
        $site = $this->createSite('test-social-render', 'Test social');
        $page = $this->createPage($site->id(), 'social', 'Social', [
            $this->createBlockData('social', ['accounts' => "psl-univ.bsky.social\n@gargron@mastodon.social", 'limit' => 3]),
        ]);
        $options = ['limit' => 3, 'reposts' => false, 'replies' => false];
        $this->cache('bluesky', 'psl-univ.bsky.social', 'Université PSL', [
            'b1' => '2026-11-04T10:00:00+00:00',
            'b2' => '2026-11-01T10:00:00+00:00',
        ], $options);
        $this->cache('mastodon', 'gargron@mastodon.social', 'Eugen', [
            'm1' => '2026-11-05T10:00:00+00:00',
            'm2' => '2026-11-02T10:00:00+00:00',
        ], $options);

        $view = $services->get('ViewHelperManager')->getRenderer();
        $blockLayout = $services->get('Omeka\BlockLayoutManager')->get('social');
        // The attributes are escaped.
        $html = html_entity_decode($blockLayout->render($view, $page->blocks()[0]), ENT_QUOTES | ENT_HTML5);

        $this->assertStringContainsString('class="block block-social"', $html);
        preg_match_all('~data-id="([^"]+)"~', $html, $matches);
        // The most recent messages first, limited to three.
        $this->assertSame(['m1', 'b1', 'm2'], $matches[1]);
        // Each message has its own network and account.
        $this->assertStringContainsString('class="network-mastodon"', $html);
        $this->assertStringContainsString('class="network-bluesky"', $html);
        $this->assertStringContainsString('Université PSL', $html);
        $this->assertStringContainsString('Eugen', $html);
        $this->assertStringContainsString('href="https://example.org/mastodon/m1"', $html);
        $this->assertStringContainsString('datetime="2026-11-05T10:00:00+00:00"', $html);
    }

    public function testCacheIsUsedWhenNoMirrorIsAvailable(): void
    {
        $services = $this->getServiceLocator();
        // A mirror that is never available.
        $services->get('Omeka\Settings')->set('blockplus_twitter_mirrors', ['http://127.0.0.1:9']);

        $block = new Social();
        $options = ['limit' => 1, 'reposts' => false, 'replies' => false];
        $method = new \ReflectionMethod($block, 'cacheFile');
        $method->setAccessible(true);
        $cacheFile = $method->invoke($block, $services, 'twitter', 'psl_univ', $options);
        $this->cacheFiles[] = $cacheFile;
        @mkdir(dirname($cacheFile), 0775, true);

        // Without cache, there is nothing to display, and the failure is
        // stored, so the mirrors are not requested for each display.
        @unlink($cacheFile);
        $this->assertNull($block->messages($services, 'twitter', 'psl_univ', $options));
        $failure = json_decode((string) file_get_contents($cacheFile), true);
        $this->assertGreaterThan(time() - 60, $failure['failed']);
        $this->assertArrayNotHasKey('messages', $failure);
        $this->assertNull($block->messages($services, 'twitter', 'psl_univ', $options));

        // An expired cache is used when the mirrors are unavailable.
        $cache = [
            'account' => ['id' => 'psl_univ', 'name' => 'psl_univ', 'fullname' => 'Université PSL', 'url' => 'https://x.com/psl_univ'],
            'messages' => [['id' => '1', 'url' => 'https://x.com/psl_univ/status/1', 'content' => '<p>Cached</p>']],
            'fetched' => time() - 10 * Social::CACHE_TTL,
        ];
        file_put_contents($cacheFile, json_encode($cache));
        $result = $block->messages($services, 'twitter', '@psl_univ', $options);
        $this->assertSame('<p>Cached</p>', $result['messages'][0]['content']);
        $failure = json_decode((string) file_get_contents($cacheFile), true);
        $this->assertSame('<p>Cached</p>', $failure['messages'][0]['content']);
        $this->assertGreaterThan(time() - 60, $failure['failed']);
    }

    public function testFormIsRendered(): void
    {
        $services = $this->getServiceLocator();
        $site = $this->createSite('test-social-form', 'Test social');
        $view = $services->get('ViewHelperManager')->getRenderer();
        $html = html_entity_decode($services->get('Omeka\BlockLayoutManager')->get('social')->form($view, $site), ENT_QUOTES | ENT_HTML5);
        $this->assertStringContainsString('[o:data][accounts]', $html);
        $this->assertStringContainsString('[o:data][reposts]', $html);
        $this->assertStringContainsString('[o:data][replies]', $html);
        // The note about privacy is displayed, without input.
        $this->assertStringContainsString('not compliant with the GDPR', $html);
        $this->assertStringNotContainsString('[o:data][privacy]', $html);
    }

    public function testUpgradeConvertsThePreviousBlocks(): void
    {
        $services = $this->getServiceLocator();
        $connection = $services->get('Omeka\Connection');
        $site = $this->createSite('test-social-upgrade', 'Test social');

        // The previous blocks cannot be created via the api, since they are no
        // longer registered.
        $previous = [
            'twitter' => [
                'account' => 'psl_univ',
                'limit' => 3,
                'retweet' => true,
                // Data of the api of Twitter, removed in version 3.4.47.
                'authorization_bearer' => 'AAAA',
                'guest_token' => '123',
            ],
            'bluesky' => ['account' => 'psl-univ.bsky.social', 'limit' => '2', 'reposts' => '0', 'replies' => '1'],
            'mastodon' => ['account' => 'gargron@mastodon.social', 'limit' => 1, 'reposts' => true, 'replies' => false],
        ];
        $pageIds = [];
        foreach ($previous as $layout => $data) {
            $page = $this->createPage($site->id(), $layout, $layout, [
                $this->createBlockData('html', ['html' => '<p>x</p>']),
            ]);
            $connection->executeStatement(
                'UPDATE `site_page_block` SET `layout` = ?, `data` = ? WHERE `page_id` = ?',
                [$layout, json_encode($data), $page->id()]
            );
            $pageIds[$layout] = $page->id();
        }

        // The script is included with "require", because the module uses
        // "require_once", so it would be run once only by process.
        $module = new \BlockPlus\Module();
        $module->setServiceLocator($services);
        $include = function (string $oldVersion, string $newVersion, $services): void {
            require dirname(__DIR__, 4) . '/data/scripts/upgrade.php';
        };
        \Closure::bind($include, $module, \BlockPlus\Module::class)('3.4.46', '3.4.48', $services);

        $this->assertSame(
            ['layout' => 'social', 'data' => ['accounts' => ['psl_univ'], 'limit' => 3, 'reposts' => true, 'replies' => false]],
            $this->blockRow($pageIds['twitter'])
        );
        $this->assertSame(
            ['layout' => 'social', 'data' => ['accounts' => ['psl-univ.bsky.social'], 'limit' => '2', 'reposts' => false, 'replies' => true]],
            $this->blockRow($pageIds['bluesky'])
        );
        $this->assertSame(
            ['layout' => 'social', 'data' => ['accounts' => ['gargron@mastodon.social'], 'limit' => 1, 'reposts' => true, 'replies' => false]],
            $this->blockRow($pageIds['mastodon'])
        );

        // The converted accounts are detected with the right network.
        $this->assertSame(['twitter', 'psl_univ'], Social::detectAccount('psl_univ'));
        $this->assertSame(['bluesky', 'psl-univ.bsky.social'], Social::detectAccount('psl-univ.bsky.social'));
        $this->assertSame(['mastodon', 'gargron@mastodon.social'], Social::detectAccount('gargron@mastodon.social'));
    }
}
