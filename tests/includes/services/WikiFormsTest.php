<?php

namespace YesWiki\Test\Ferme\Service;

use YesWiki\Bazar\Service\FormManager;
use YesWiki\Core\Service\DbService;
use YesWiki\Ferme\Service\WikiCreator;
use YesWiki\Ferme\Service\WikiDatabase;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * The forms a new wiki is born with: pages, never a table of their own.
 */
class WikiFormsTest extends YesWikiTestCase
{
    private const FORM = ['bn_id_nature' => '7', 'bn_label_nature' => "L'été", 'bn_ce_i18n' => 'fr', 'bn_template' => 'texte***bf_titre***Titre***255***255*** *** ***text***1***', 'bn_activitypub_username' => 'secret'];

    private \mysqli $db;
    private string $prefix;
    private string $model;

    protected function setUp(): void
    {
        $wiki = $GLOBALS['wiki'] = self::getWiki();
        $this->prefix = 'ferme_test_' . bin2hex(random_bytes(4)) . '_';
        $this->db = (new WikiDatabase())->connect($wiki->config);
        $this->model = tempnam(sys_get_temp_dir(), 'ferme-model-');
    }

    protected function tearDown(): void
    {
        foreach (WikiDatabase::everyTable() as $table) {
            $this->db->query('DROP TABLE IF EXISTS `' . $this->prefix . $table . '`');
        }
        $this->db->close();
        unlink($this->model);
    }

    public function testTheDefaultWikiHasItsFormsInPages(): void
    {
        $this->needsFormPages();

        $this->createWiki('setup/sql/default-content.sql');

        $this->assertSame([], (new WikiDatabase())->missingTables($this->db, $this->prefix));
        $this->assertNotContains('nature', (new WikiDatabase())->existingTables($this->db, $this->prefix));
        $this->assertSame([1, 2, 3, 4], array_keys($this->forms()));
    }

    public function testAModelOfAWikiWithFormPagesFillsPages(): void
    {
        $this->needsFormPages();

        file_put_contents($this->model, $this->formsSql(['7' => self::FORM + ['tag' => 'l-ete']]));

        $this->createWiki($this->model);

        $this->assertNotContains('nature', (new WikiDatabase())->existingTables($this->db, $this->prefix));
        $this->assertSame("L'été", $this->forms()['7']['label']);
        $this->assertSame('bf_titre', $this->forms()['7']['template'][0]['name']);
        $acls = $this->db->query("SELECT privilege, list FROM `{$this->prefix}acls` WHERE page_tag = 'l-ete' ORDER BY privilege")->fetch_all();
        $this->assertSame([['comment', 'comments-closed'], ['read', '*'], ['write', '@admins']], $acls);
    }

    public function testAModelOfAnOlderWikiFillsTheTableItsMigrationsConvert(): void
    {
        file_put_contents($this->model, $this->formsSql(['7' => self::FORM]));
        $this->assertStringNotContainsString('secret', file_get_contents($this->model));

        $this->createWiki($this->model);

        $row = $this->db->query("SELECT * FROM `{$this->prefix}nature`")->fetch_assoc();
        $this->assertSame(self::FORM['bn_template'], $row['bn_template']);
        $this->assertSame([], $this->forms());
    }

    private function needsFormPages(): void
    {
        if (!method_exists(FormManager::class, 'newPageBody')) {
            $this->markTestSkipped('this YesWiki keeps its forms in a table');
        }
    }

    private function createWiki(string $modelFile): void
    {
        $creator = $GLOBALS['wiki']->services->get(WikiCreator::class);
        $replacements = ['prefix' => $this->prefix, 'siteTitle' => 'T', 'WikiName' => 'WikiAdmin', 'hashedpassword' => 'x', 'email' => 't@example.org', 'rootPage' => 'PagePrincipale', 'url' => 'https://example.org/?'];
        $creator->runSqlFile($this->db, 'setup/sql/create-tables.sql', $replacements);
        (new \ReflectionMethod($creator, 'createFormsTableOfAnOlderModel'))->invoke($creator, $this->db, $this->prefix, $modelFile);
        $creator->runSqlFile($this->db, $modelFile, $replacements);
    }

    private function forms(): array
    {
        $forms = [];
        $rows = $this->db->query("SELECT body FROM `{$this->prefix}pages` WHERE tag IN (SELECT resource FROM `{$this->prefix}triples` WHERE value = 'form')");
        foreach ($rows as $row) {
            $form = json_decode($row['body'], true);
            $forms[$form['id']] = $form;
        }
        ksort($forms);

        return $forms;
    }

    private function formsSql(array $forms): string
    {
        require_once 'tools/ferme/actions/generateModelAction.php';
        $action = new \GenerateModelAction();
        $action->setWiki($GLOBALS['wiki']);
        (new \ReflectionProperty($action, 'dbService'))->setValue($action, $GLOBALS['wiki']->services->get(DbService::class));

        return (new \ReflectionMethod($action, 'formsSql'))->invoke($action, $forms);
    }
}
