<?php

namespace YesWiki\Test\Ferme\Service;

use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use YesWiki\Ferme\Service\FarmConfig;
use YesWiki\Ferme\Service\FileSystem;
use YesWiki\Ferme\Service\SymlinkProbe;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

#[CoversMethod(SymlinkProbe::class, 'refuses')]
#[CoversMethod(SymlinkProbe::class, 'linkable')]
class SymlinkProbeTest extends YesWikiTestCase
{
    private string $tmp;
    private array $saved;
    private int $requests = 0;

    protected function setUp(): void
    {
        $this->saved = self::getWiki()->config;
        $this->tmp = sys_get_temp_dir() . '/ferme-probe-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmp . '/source/styles', 0777, true);
        mkdir($this->tmp . '/wikis');
        file_put_contents($this->tmp . '/source/styles/yeswiki-base.css', 'body{}');
    }

    protected function tearDown(): void
    {
        self::getWiki()->config = $this->saved;
        (new FileSystem())->rrmdir($this->tmp);
    }

    public static function answers(): array
    {
        return [
            'links served' => [200, 200, false],
            'links forbidden' => [200, 403, true],
            'links not found' => [200, 404, true],
            'farm behind a password' => [401, 401, false],
            'server out of reach' => [0, 0, false],
            'server in trouble' => [200, 503, false],
        ];
    }

    #[DataProvider('answers')]
    public function testOnlyARefusedLinkBesideAServedFileCounts(int $control, int $linked, bool $refused)
    {
        $probe = $this->probe($control, $linked);

        $this->assertSame($refused, $probe->refuses($this->tmp . '/source'));
        $this->assertSame(['.', '..'], scandir($this->tmp . '/wikis'), 'the probe cleans up');
        $this->assertFileExists($this->tmp . '/source/styles/yeswiki-base.css');
    }

    public function testTheServerIsAskedOnce()
    {
        $probe = $this->probe(200, 403);

        $probe->refuses($this->tmp . '/source');
        $probe->refuses($this->tmp . '/source/');

        $this->assertSame(2, $this->requests);
    }

    public function testRefusedLinksLeaveOnlyWhatTheFarmCannotCopy()
    {
        $this->settings(['styles', 'custom']);

        $this->assertSame(['custom'], $this->probe(200, 403)->linkable($this->tmp . '/source'));
        $this->assertSame(['styles', 'custom'], $this->probe(200, 200)->linkable($this->tmp . '/source'));
    }

    public function testAnEmptySettingAsksNothing()
    {
        $this->settings([]);

        $this->assertSame([], $this->probe(200, 200)->linkable($this->tmp . '/source'));
        $this->assertSame(0, $this->requests);
    }

    private function settings(array $symlinked): void
    {
        self::getWiki()->config['yeswiki_files'] = ['styles', 'index.php'];
        self::getWiki()->config['yeswiki_symlinked_files'] = $symlinked;
    }

    private function probe(int $control, int $linked): SymlinkProbe
    {
        $config = $this->createStub(FarmConfig::class);
        $config->method('rootUrl')->willReturn('https://ferme.test/');
        $config->method('basePath')->willReturn($this->tmp . '/wikis');

        $probe = new SymlinkProbe(self::getWiki(), $config, new FileSystem());
        $probe->useClient(new MockHttpClient(function (string $method, string $url) use ($control, $linked) {
            $this->requests++;
            $status = str_ends_with($url, '/control.css') ? $control : $linked;

            return $status === 0 ? new MockResponse('', ['error' => 'unreachable']) : new MockResponse('', ['http_code' => $status]);
        }));

        return $probe;
    }
}
