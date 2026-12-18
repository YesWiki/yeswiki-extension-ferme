<?php

namespace YesWiki\Test\Ferme\Service;

use PHPUnit\Framework\Attributes\CoversMethod;
use YesWiki\Core\Entity\ConfigurationFile;
use YesWiki\Core\Service\ConfigurationService;
use YesWiki\Ferme\Exception\WikiBusyException;
use YesWiki\Ferme\Service\CustomAside;
use YesWiki\Ferme\Service\ExtensionVersions;
use YesWiki\Ferme\Service\FarmConfig;
use YesWiki\Ferme\Service\FileSystem;
use YesWiki\Ferme\Service\FolderLock;
use YesWiki\Ferme\Service\StatsRefresher;
use YesWiki\Ferme\Service\SymlinkProbe;
use YesWiki\Ferme\Service\WikiConfigEditor;
use YesWiki\Ferme\Service\WikiDatabase;
use YesWiki\Ferme\Service\WikiHibernator;
use YesWiki\Ferme\Service\WikiUpdater;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

#[CoversMethod(WikiUpdater::class, 'update')]
#[CoversMethod(WikiUpdater::class, 'updateExtensions')]
class WikiUpdaterTest extends YesWikiTestCase
{
    private string $tmp;
    private string $master;
    private string $wikiDir;
    private string $back;
    private $wikiApp;

    protected function setUp(): void
    {
        $this->wikiApp = self::getWiki();
        $this->back = (string)getcwd();
        $this->tmp = sys_get_temp_dir() . '/ferme-update-' . bin2hex(random_bytes(6));
        $this->master = $this->tmp . '/maitre';
        $this->wikiDir = $this->master . '/monwiki';

        mkdir($this->master . '/includes/commands', 0777, true);
        mkdir($this->wikiDir . '/includes/commands', 0777, true);
        file_put_contents(
            $this->master . '/includes/constants.php',
            "<?php\ndefine('YESWIKI_VERSION', 'doryphore');\ndefine('YESWIKI_RELEASE', '4.6.8');\n"
        );
        file_put_contents($this->master . '/includes/commands/console', "#!/usr/bin/env php\n<?php\necho \"rien a migrer\\n\";\n");
        chmod($this->master . '/includes/commands/console', 0755);
        file_put_contents($this->wikiDir . '/includes/constants.php', "<?php\ndefine('YESWIKI_RELEASE', '4.6.0');\n");
        copy($this->master . '/includes/commands/console', $this->wikiDir . '/includes/commands/console');
        chmod($this->wikiDir . '/includes/commands/console', 0755);
        $this->writeConfig('hibernate');

        $this->wikiApp->config['yeswiki_files'] = ['includes'];
        $this->wikiApp->config['yeswiki_symlinked_files'] = [];
        $this->wikiApp->config['yeswiki_empty_folders'] = [];
        $this->wikiApp->config['yeswiki-farm-extra-tools'] = [];

        class_exists(ConfigurationFile::class);
        class_exists(WikiBusyException::class);
        chdir($this->master);
    }

    protected function tearDown(): void
    {
        chdir($this->back);
        (new FileSystem())->rrmdir($this->tmp);
    }

    public function testAHibernatingWikiIsUpdatedThenPutBackToSleep()
    {
        $report = $this->updater()->update($this->wikiDir, ['backup' => false, 'sourceDir' => $this->master]);

        $this->assertSame('updated', $report['status']);
        $this->assertStringContainsString('4.6.8', file_get_contents($this->wikiDir . '/includes/constants.php'), 'le wiki a le nouveau coeur');
        $this->assertSame('hibernate', $this->readConfig()['wiki_status'], 'le wiki se rendort');
        $this->assertSame($this->wikiApp->config['yeswiki_release'], $this->readConfig()['yeswiki_release'], 'la version du maitre est posee');
        $this->assertSame($this->wikiApp->config['yeswiki_version'], $this->readConfig()['yeswiki_version']);
    }

    public function testAnAwakeWikiKeepsItsStatus()
    {
        $this->writeConfig('running');

        $this->updater()->update($this->wikiDir, ['backup' => false, 'sourceDir' => $this->master]);

        $this->assertSame('running', $this->readConfig()['wiki_status']);
    }

    public function testMigrateOnlyLeavesTheFilesAloneAndStillStampsTheVersion()
    {
        $report = $this->updater()->update($this->wikiDir, ['backup' => false, 'sourceDir' => $this->master, 'migrateOnly' => true]);

        $this->assertSame('updated', $report['status']);
        $this->assertStringContainsString('4.6.0', file_get_contents($this->wikiDir . '/includes/constants.php'), 'le coeur du wiki n\'a pas bouge');
        $this->assertSame($this->wikiApp->config['yeswiki_release'], $this->readConfig()['yeswiki_release']);
        $this->assertSame('hibernate', $this->readConfig()['wiki_status']);
    }

    public function testAWikiWithAnEmptyPrivateFolderGetsTheOneCoreChecksBeforeUpdating()
    {
        mkdir($this->wikiDir . '/private');

        $report = $this->updater()->update($this->wikiDir, ['backup' => false, 'sourceDir' => $this->master]);

        $this->assertDirectoryExists($this->wikiDir . '/private/backups');
        $this->assertContains(_t('FERME_CLI_PRIVATE_CREATED'), $report['messages']);
    }

    public function testAWikiCoreIsWorkingOnIsRefused()
    {
        $this->writeConfig('updating');

        $this->expectException(WikiBusyException::class);
        $this->updater()->update($this->wikiDir, ['backup' => false, 'sourceDir' => $this->master]);
    }

    public function testTheExtensionsTheWikiOwnsAreOfferedEvenWhenTheFarmHasThemToo()
    {
        $this->extension($this->master, 'ferme', '4.2.6');
        $this->extension($this->wikiDir, 'ferme', '4.2.0');
        $this->extension($this->master, 'bazar');
        $this->extension($this->wikiDir, 'bazar');
        $this->extension($this->wikiDir, 'lms', '1.3.10');
        $this->extension($this->master, 'lent', '1.0.0');
        symlink($this->master . '/tools/lent', $this->wikiDir . '/tools/lent');
        $this->extension($this->master, 'copied', '1.0.0');
        $this->extension($this->wikiDir, 'copied', '1.0.0');
        $this->wikiApp->config['yeswiki-farm-extra-tools'] = ['copied'];

        $versions = $this->createPartialMock(ExtensionVersions::class, ['toUpgrade', 'unpublished']);
        $versions->method('unpublished')->willReturn([]);
        $versions->expects($this->once())->method('toUpgrade')
            ->with($this->wikiDir, ['ferme', 'lms'])
            ->willReturn([]);

        $report = $this->updater($versions)->updateExtensions($this->wikiDir, ['sourceDir' => $this->master]);

        $this->assertSame('uptodate', $report['status']);
    }

    public function testOnAVersionChangeTheExtensionsComeFromTheNewVersionBeforeTheCore()
    {
        $this->writeConfig('running', 'doryphore-dev');
        $log = $this->tmp . '/console.log';
        $this->console($this->wikiDir, 'old', $log);
        $this->console($this->master, 'new', $log);
        $versions = $this->createPartialMock(ExtensionVersions::class, ['toUpgrade', 'unpublished']);
        $versions->method('unpublished')->willReturn([]);
        $versions->expects($this->once())->method('toUpgrade')->willReturn(['lms']);

        $this->updater($versions)->update($this->wikiDir, ['backup' => false, 'sourceDir' => $this->master]);

        $version = $this->wikiApp->config['yeswiki_version'];
        $this->assertSame(
            ['old upgrade lms ' . $version, 'new migrate ' . $version],
            file($log, FILE_IGNORE_NEW_LINES),
            'les extensions de la nouvelle version passent avec l\'ancien coeur, les migrations avec le nouveau'
        );
    }

    public function testAnOldHerseLetsTheConsoleThroughWithTheWikiCredentials()
    {
        $this->writeConfig('running', 'doryphore', "  'herse_id' => 'gardien',\n  'herse_password' => 'secret',\n");
        $log = $this->tmp . '/console.log';
        $this->herseConsole($this->master, $log);

        $report = $this->updater()->update($this->wikiDir, ['backup' => false, 'sourceDir' => $this->master]);

        $this->assertSame('updated', $report['status']);
        $this->assertSame(['migrate'], file($log, FILE_IGNORE_NEW_LINES), 'la herse a laisse passer la console');
    }

    public function testAConsoleTheHerseRefusesIsAFailureAndTheVersionIsNotStamped()
    {
        $this->writeConfig('hibernate', 'doryphore', "  'herse_id' => 'gardien',\n  'herse_password' => 'autre',\n");
        $this->herseConsole($this->master, $this->tmp . '/console.log', 'secret');

        $error = '';
        try {
            $this->updater()->update($this->wikiDir, ['backup' => false, 'sourceDir' => $this->master]);
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }
        $this->assertStringContainsString('Accès interdit', $error, 'un refus de la herse fait echouer la mise a jour');
        $this->assertSame('4.6.0', $this->readConfig()['yeswiki_release'], 'la version n\'est pas inscrite');
        $this->assertSame('hibernate', $this->readConfig()['wiki_status'], 'le wiki se rendort quand meme');
    }

    public function testTheExtensionsOfAHibernatingWikiAreUpgradedAwakeThenItGoesBackToSleep()
    {
        $this->extension($this->wikiDir, 'lms', '1.3.10');
        file_put_contents(
            $this->wikiDir . '/includes/commands/console',
            "<?php\n\$wakkaConfig = [];\ninclude 'wakka.config.php';\nif (\$wakkaConfig['wiki_status'] === 'hibernate') {\n  fwrite(STDERR, 'lecture seule');\n  exit(1);\n}\necho 'ok';\n"
        );
        $versions = $this->createPartialMock(ExtensionVersions::class, ['toUpgrade', 'unpublished']);
        $versions->method('unpublished')->willReturn([]);
        $versions->expects($this->once())->method('toUpgrade')->willReturn(['lms']);

        $report = $this->updater($versions)->updateExtensions($this->wikiDir, ['sourceDir' => $this->master]);

        $this->assertSame('updated', $report['status']);
        $this->assertSame('hibernate', $this->readConfig()['wiki_status'], 'le wiki se rendort');
    }

    public function testAMigrationThatFailsWithExitCodeZeroIsAFailureAndTheVersionIsNotStamped()
    {
        $this->writeConfig('running');
        file_put_contents(
            $this->wikiDir . '/includes/commands/console',
            "<?php\necho \"Starting migrations\\nErreur | Migration CheckSQLTablesThenFixThem (20240425000000) failed\\n\";\n"
        );

        $error = '';
        try {
            $this->updater()->update($this->wikiDir, ['backup' => false, 'sourceDir' => $this->master, 'migrateOnly' => true]);
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }
        $this->assertStringContainsString('CheckSQLTablesThenFixThem', $error, 'une migration en erreur fait echouer la mise a jour');
        $this->assertSame('4.6.0', $this->readConfig()['yeswiki_release'], 'la version n\'est pas inscrite');
    }

    private function herseConsole(string $root, string $log, ?string $expected = null): void
    {
        $password = $expected === null ? "\$wakkaConfig['herse_password']" : var_export($expected, true);
        file_put_contents(
            $root . '/includes/commands/console',
            "<?php\n\$wakkaConfig = [];\ninclude 'wakka.config.php';\n"
            . "if ((\$_SERVER['PHP_AUTH_USER'] ?? '') !== \$wakkaConfig['herse_id'] || (\$_SERVER['PHP_AUTH_PW'] ?? '') !== " . $password . ") {\n  echo 'Accès interdit';\n  exit;\n}\n"
            . "file_put_contents('" . $log . "', implode(' ', array_slice(\$argv, 1)) . \"\\n\", FILE_APPEND);\n"
        );
    }

    private function console(string $root, string $label, string $log): void
    {
        file_put_contents(
            $root . '/includes/commands/console',
            "<?php\n\$wakkaConfig = [];\ninclude 'wakka.config.php';\nfile_put_contents('" . $log . "', '" . $label . " ' . implode(' ', array_slice(\$argv, 1)) . ' ' . \$wakkaConfig['yeswiki_version'] . \"\\n\", FILE_APPEND);\n"
        );
    }

    public function testAnExtensionTheWikiLostTheReleaseOfIsOfferedWhenTheFarmPublishesOne()
    {
        $this->extension($this->master, 'bazar');
        $this->extension($this->wikiDir, 'bazar');
        $this->extension($this->master, 'stats', '4.1.1');
        $this->extension($this->wikiDir, 'stats');

        $versions = $this->createPartialMock(ExtensionVersions::class, ['toUpgrade', 'unpublished']);
        $versions->method('unpublished')->willReturn([]);
        $versions->expects($this->once())->method('toUpgrade')
            ->with($this->wikiDir, ['stats'])
            ->willReturn([]);

        $report = $this->updater($versions)->updateExtensions($this->wikiDir, ['sourceDir' => $this->master]);

        $this->assertSame('uptodate', $report['status']);
    }

    public function testLinksTheServerRefusesAreReplacedByCopies()
    {
        (new FileSystem())->remove($this->wikiDir . '/includes');
        symlink($this->master . '/includes', $this->wikiDir . '/includes');
        $this->wikiApp->config['yeswiki_symlinked_files'] = ['includes'];
        $probe = $this->createStub(SymlinkProbe::class);
        $probe->method('linkable')->willReturn([]);

        $report = $this->updater(null, $probe)->update($this->wikiDir, ['backup' => false, 'sourceDir' => $this->master]);

        $this->assertFalse(is_link($this->wikiDir . '/includes'));
        $this->assertFileExists($this->wikiDir . '/includes/constants.php');
        $this->assertFileExists($this->master . '/includes/constants.php');
        $this->assertContains(_t('FERME_SYMLINK_REFUSED'), $report['messages']);
    }

    public function testWhatTheFarmLendsIsLinkedByARelativePath()
    {
        $this->wikiApp->config['yeswiki_symlinked_files'] = ['includes'];
        $probe = $this->createStub(SymlinkProbe::class);
        $probe->method('linkable')->willReturn(['includes']);

        $this->updater(null, $probe)->update($this->wikiDir, ['backup' => false, 'sourceDir' => $this->master]);

        $this->assertSame('../includes', readlink($this->wikiDir . '/includes'));
        $this->assertFileExists($this->wikiDir . '/includes/constants.php');
    }

    private function extension(string $root, string $name, ?string $release = null): void
    {
        mkdir($root . '/tools/' . $name, 0777, true);
        if ($release !== null) {
            file_put_contents($root . '/tools/' . $name . '/infos.json', json_encode(['release' => $release]));
        }
    }

    private function updater(?ExtensionVersions $versions = null, ?SymlinkProbe $probe = null): WikiUpdater
    {
        $lock = new FolderLock();
        $lock->useDirectory($this->tmp . '/locks');
        $editor = new WikiConfigEditor(
            $this->wikiApp,
            $this->createStub(FarmConfig::class),
            $this->wikiApp->services->get(ConfigurationService::class)
        );
        $hibernator = new WikiHibernator($this->createStub(FarmConfig::class), $editor, $lock);

        return new WikiUpdater(
            $this->wikiApp,
            $this->createStub(FarmConfig::class),
            new FileSystem(),
            $editor,
            $this->createStub(WikiDatabase::class),
            $this->createStub(CustomAside::class),
            $versions ?? $this->createStub(ExtensionVersions::class),
            $lock,
            $hibernator,
            $this->createStub(StatsRefresher::class),
            $probe ?? $this->createStub(SymlinkProbe::class)
        );
    }

    private function writeConfig(string $status, string $version = 'doryphore', string $extra = ''): void
    {
        file_put_contents(
            $this->wikiDir . '/wakka.config.php',
            "<?php\n\$wakkaConfig = [\n  'wakka_name' => 'Mon wiki',\n  'yeswiki_version' => '" . $version . "',\n  'yeswiki_release' => '4.6.0',\n  'wiki_status' => '" . $status . "',\n" . $extra . "];\n"
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function readConfig(): array
    {
        $wakkaConfig = [];
        include $this->wikiDir . '/wakka.config.php';

        return $wakkaConfig;
    }
}
