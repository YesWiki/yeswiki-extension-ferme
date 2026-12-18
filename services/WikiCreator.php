<?php

namespace YesWiki\Ferme\Service;

use YesWiki\Ferme\Exception\WikiCreationException;
use YesWiki\Wiki;

class WikiCreator
{
    public const ROBOTS_META = 'noindex,nofollow,max-image-preview:none,noarchive,noimageindex';
    public const ROBOTS_TXT = "User-agent: *\nDisallow: /\n";
    private const FORMS_TABLE = <<<'SQL'
        CREATE TABLE IF NOT EXISTS `%s` (
          `bn_id_nature` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
          `bn_label_nature` varchar(255) DEFAULT NULL,
          `bn_description` text  DEFAULT NULL,
          `bn_condition` text DEFAULT NULL,
          `bn_sem_template` text DEFAULT NULL,
          `bn_sem_reverse_template` text DEFAULT NULL,
          `bn_activitypub_enable` tinyint(1) NOT NULL DEFAULT 0,
          `bn_template` text NOT NULL,
          `bn_ce_i18n` varchar(5) NOT NULL,
          `bn_only_one_entry` enum('Y','N') NOT NULL DEFAULT 'N',
          `bn_only_one_entry_message` text DEFAULT NULL,
          PRIMARY KEY (`bn_id_nature`)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci ENGINE=InnoDB
        SQL;

    protected $wiki;
    protected $config;
    protected $files;
    protected $yeswicli;
    protected $mattermost;
    protected $lock;
    protected $welcome;
    protected $probe;

    public function __construct(
        Wiki $wiki,
        FarmConfig $config,
        FileSystem $files,
        Yeswicli $yeswicli,
        MattermostNotifier $mattermost,
        FolderLock $lock,
        WelcomeMailer $welcome,
        SymlinkProbe $probe
    ) {
        $this->wiki = $wiki;
        $this->config = $config;
        $this->files = $files;
        $this->yeswicli = $yeswicli;
        $this->mattermost = $mattermost;
        $this->lock = $lock;
        $this->welcome = $welcome;
        $this->probe = $probe;
    }

    public function createFromEntry(array $entry, string $fieldName, string $theme = '0', string $model = 'default-content'): void
    {
        $this->checkChoices($entry, $theme, $model);

        $entry = $this->resolveWikiName($entry, $fieldName);
        $entry = $this->resolveEmail($entry, $fieldName);

        if ($this->wiki->config['yeswiki-farm-create-user']) {
            $this->createFarmUser($entry, $fieldName);
        }

        $folder = $entry[$fieldName];
        $destfolder = $this->config->wikiDir($folder);

        if (!$this->lock->acquire($destfolder, _t('FERME_LOCK_CREATE'))) {
            throw new WikiCreationException(_t('FERME_FOLDER_BUSY') . ' ' . $folder, $fieldName);
        }

        try {
            if (is_dir($destfolder)) {
                throw new WikiCreationException(_t('FERME_ADDRESS_TAKEN_1') . ' ' . $this->config->rootUrl() . $folder . ' ' . _t('FERME_ADDRESS_TAKEN_2'), $fieldName);
            }
            if (!is_writable($this->config->rootFolder())) {
                throw new WikiCreationException('Le dossier ' . $this->config->rootFolder() . ' n\'est pas accessible en écriture');
            }

            try {
                $this->copyWikiFiles(getcwd() . DIRECTORY_SEPARATOR, $destfolder);
            } catch (\Throwable $th) {
                $this->files->remove($destfolder);

                throw $th;
            }

            $this->writeRobotsFile($destfolder);

            $prefix = $this->tablePrefix($entry, $fieldName);
            $config = $this->buildWikiConfig($entry, $fieldName, $prefix, $this->resolveRights($entry, $fieldName), $this->config->theme($theme));
            $this->writeWikiConfig($destfolder, $config);

            $link = $this->createDbConnection();
            $sqlReport = $this->createWikiDatabase($link, $prefix, [
                'prefix' => $prefix,
                'siteTitle' => $config['wakka_name'],
                'WikiName' => $entry[$fieldName . '_wikiname'],
                'hashedpassword' => md5($entry[$fieldName . '_password']),
                'email' => $entry[$fieldName . '_email'],
                'rootPage' => $config['root_page'],
            ], $model);

            $this->reportSql($sqlReport);

            if ($model !== 'default-content') {
                $this->copyModelFiles($model, $destfolder);
            }

            if (!empty($entry['access-username'])) {
                $this->createWikiUser($link, $prefix, $entry, $fieldName);
            }

            if (!empty($entry['yeswiki-farm-options'])) {
                $this->applyOptions($prefix, $entry['yeswiki-farm-options']);
            }

            $this->reportMigration($this->yeswicli->migrate($destfolder));

            $this->createGroup($prefix, $entry);

            $this->mattermost->created($entry, $folder);

            $this->greet($entry, $fieldName);
        } finally {
            $this->lock->release($destfolder);
        }
    }

    // Send the welcome mail, without failing a creation that already succeeded
    private function greet(array $entry, string $fieldName): void
    {
        try {
            $this->welcome->send($entry, (string)$entry[$fieldName . '_wikiname'], new \DateTimeImmutable('today'));
        } catch (\Throwable $throwable) {
            $this->warn(_t('FERME_WELCOME_MAIL_FAILED') . ' ' . $throwable->getMessage());
        }
    }

    // Refuse a theme, model, acl or option the farm does not offer
    private function checkChoices(array $entry, string $theme, string $model): void
    {
        if ($model !== 'default-content' && !in_array($model, $this->wiki->config['yeswiki-farm-models'], true)) {
            throw new WikiCreationException(_t('FERME_INVALID_MODEL_NAME') . ' "' . $model . '"');
        }

        if (!isset($this->wiki->config['yeswiki-farm-themes'][$theme])) {
            throw new WikiCreationException(_t('FERME_INVALID_THEME') . ' "' . $theme . '"');
        }

        $acl = $entry['yeswiki-farm-acls'] ?? '';
        if (!is_scalar($acl) || !isset($this->wiki->config['yeswiki-farm-acls'][$acl])) {
            throw new WikiCreationException(_t('FERME_INVALID_ACL') . ' "' . (is_scalar($acl) ? $acl : '') . '"');
        }

        foreach (array_filter(explode(',', (string)($entry['yeswiki-farm-options'] ?? ''))) as $option) {
            if (!isset($this->wiki->config['yeswiki-farm-options'][$option])) {
                throw new WikiCreationException(_t('FERME_INVALID_OPTION') . ' "' . $option . '"');
            }
        }
    }

    private function resolveWikiName(array $entry, string $fieldName): array
    {
        if ($entry[$fieldName . '_wikiname'] !== '{{folder}}') {
            return $entry;
        }

        $entry[$fieldName . '_wikiname'] = genere_nom_wiki($entry[$fieldName], 0);
        if ($this->wiki->LoadUser($entry[$fieldName . '_wikiname'])) {
            throw new WikiCreationException(_t('FERME_USER_TAKEN_1') . ' ' . $entry[$fieldName . '_wikiname'] . ' ' . _t('FERME_USER_TAKEN_2'), $fieldName);
        }

        return $entry;
    }

    private function resolveEmail(array $entry, string $fieldName): array
    {
        $key = $fieldName . '_email';
        if (!empty($entry[$key]) && !empty($entry[$entry[$key]])) {
            $entry[$key] = $entry[$entry[$key]];
        }

        return $entry;
    }

    private function resolveRights(array $entry, string $fieldName): array
    {
        $rights = $this->config->acl($entry['yeswiki-farm-acls']);
        $username = !empty($entry['access-username']) ? $entry['access-username'] : $entry[$fieldName . '_wikiname'];

        foreach (['write', 'read', 'comments'] as $right) {
            if ($rights[$right] == '{{user}}') {
                $rights[$right] = $username;
            }
        }

        return $rights;
    }

    private function tablePrefix(array $entry, string $fieldName): string
    {
        return empty($entry['bf_prefixe'])
            ? $this->wiki->config['yeswiki-farm-prefix'] . str_replace('-', '_', $entry[$fieldName]) . '__'
            : $entry['bf_prefixe'];
    }

    private function copyWikiFiles(string $srcfolder, string $destfolder): void
    {
        $symlinked = $this->probe->linkable($srcfolder);

        $this->makeDir($destfolder);
        foreach ($this->wiki->config['yeswiki_empty_folders'] as $folder) {
            if (!in_array($folder, $symlinked)) {
                $this->makeDir($destfolder . $folder);
            }
        }

        foreach ($this->wiki->config['yeswiki_files'] as $file) {
            if (in_array($file, $symlinked)) {
                continue;
            }
            if (!file_exists($srcfolder . $file)) {
                $this->warn(_t('FERME_EXTRA_MISSING') . ' ' . $file);

                continue;
            }
            $this->makeDir(dirname($destfolder . $file));
            $this->copyOrFail($srcfolder . $file, $destfolder . $file);
        }

        foreach ($symlinked as $file) {
            $this->linkOrFail($srcfolder . $file, $destfolder . $file);
        }
        WikiArchiver::ensurePrivateIn($destfolder, []);
        $this->linkOrFail($srcfolder . WikiSymlinker::GUARD_SOURCE, $destfolder . WikiSymlinker::GUARD_LINK);

        foreach (['themes' => 'yeswiki-farm-extra-themes', 'tools' => 'yeswiki-farm-extra-tools'] as $parent => $configKey) {
            foreach ($this->wiki->config[$configKey] as $dir) {
                if (in_array($parent . '/' . $dir, $symlinked)) {
                    continue;
                }
                $source = $srcfolder . $parent . DIRECTORY_SEPARATOR . $dir;
                if (!file_exists($source)) {
                    $this->warn(_t('FERME_EXTRA_MISSING') . ' ' . $parent . '/' . $dir);

                    continue;
                }
                $this->copyOrFail($source, $destfolder . $parent . DIRECTORY_SEPARATOR . $dir);
            }
        }
    }

    private function copyModelFiles(string $model, string $destfolder): void
    {
        foreach (['files', 'custom'] as $dir) {
            $source = $this->config->modelDir($model) . '/' . $dir;
            if (is_dir($source)) {
                $this->copyOrFail($source, $destfolder . $dir);
            }
        }
    }

    // Copies a folder, and names the missing files rather than handing over a half-installed wiki
    private function copyOrFail(string $source, string $dest): void
    {
        if ($this->files->copyRecursive($source, $dest) === true) {
            return;
        }

        throw new WikiCreationException(_t('FERME_COPY_INCOMPLETE') . ' ' . $source . ' : ' . $this->files->failureSummary());
    }

    // What the wiki borrows from the farm rather than copying, folder above included
    private function linkOrFail(string $source, string $dest): void
    {
        $this->makeDir(dirname($dest));
        if (is_link($dest) || $this->files->link($source, $dest)) {
            return;
        }

        throw new WikiCreationException(_t('FERME_SYMLINK_FAILED') . ' ' . $dest);
    }

    private function makeDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new WikiCreationException(_t('FERME_CLI_CANNOT_CREATE_DIR') . ' ' . $dir);
        }
    }

    private function buildWikiConfig(array $entry, string $fieldName, string $prefix, array $rights, array $theme): array
    {
        $config = [
            'wakka_version' => $this->wiki->config['wakka_version'],
            'wikini_version' => $this->wiki->config['wikini_version'],
            'yeswiki_version' => $this->wiki->config['yeswiki_version'],
            'yeswiki_release' => $this->wiki->config['yeswiki_release'],
            'debug' => $this->wiki->config['debug'],
            'mysql_host' => $this->wiki->config['mysql_host'],
            'mysql_database' => $this->wiki->config['mysql_database'],
            'mysql_user' => $this->wiki->config['mysql_user'],
            'mysql_password' => $this->wiki->config['mysql_password'],
            'table_prefix' => $prefix,
            'root_page' => $this->wiki->config['yeswiki-farm-homepage'],
            'wakka_name' => addslashes($entry['bf_titre']),
            'base_url' => $this->config->rootUrl() . $entry[$fieldName] . '/?',
            'rewrite_mode' => $this->wiki->config['rewrite_mode'],
            'meta_keywords' => $this->wiki->config['meta_keywords'],
            'meta_description' => $this->wiki->config['meta_description'],
            'action_path' => 'actions',
            'handler_path' => 'handlers',
            'header_action' => 'header',
            'footer_action' => 'footer',
            'navigation_links' => $this->wiki->config['navigation_links'],
            'referrers_purge_time' => $this->wiki->config['referrers_purge_time'],
            'pages_purge_time' => $this->wiki->config['pages_purge_time'],
            'default_write_acl' => $rights['write'],
            'default_read_acl' => $rights['read'],
            'default_comment_acl' => $rights['comments'],
            'preview_before_save' => $this->wiki->config['preview_before_save'],
            'allow_raw_html' => $this->wiki->config['allow_raw_html'],
            'default_language' => $this->wiki->config['default_language'],
            'favorite_theme' => $theme['theme'],
            'favorite_style' => $theme['style'],
            'favorite_squelette' => $theme['squelette'],
            'favorite_preset' => $theme['preset'] ?? '',
            'favorite_background_image' => $theme['bg-img'] ?? '',
            'source_url' => $this->wiki->href('', $entry['id_fiche'] ?? genere_nom_wiki($entry['bf_titre'])),
            'db_charset' => 'utf8mb4',
        ];

        if (
            isset($this->wiki->config['yeswiki-farm-extra-config'])
            and is_array($this->wiki->config['yeswiki-farm-extra-config'])
        ) {
            $extraConfig = $this->wiki->config['yeswiki-farm-extra-config'];
            $config = array_merge($config, $extraConfig);
            $config[WikiConfigEditor::LOCKED_PARAMS] = WikiConfigEditor::lockParams($extraConfig, array_keys($extraConfig));
        }

        if ($this->blocksRobots()) {
            $config['meta'] = array_merge(is_array($config['meta'] ?? null) ? $config['meta'] : [], ['robots' => self::ROBOTS_META]);
        }

        if (isset($entry['bf_description'])) {
            $config['meta_description'] = addslashes(
                substr(
                    str_replace('<br>', ' ', strip_tags($entry['bf_description'], '<br>')),
                    0,
                    150
                )
            );
        }

        return $config;
    }

    // Whether new wikis ask search engines to stay away, which takes from spammers what they come for
    private function blocksRobots(): bool
    {
        return filter_var($this->wiki->config['yeswiki-farm-block-robots'] ?? true, FILTER_VALIDATE_BOOL);
    }

    private function writeRobotsFile(string $destfolder): void
    {
        if ($this->blocksRobots() && file_put_contents($destfolder . 'robots.txt', self::ROBOTS_TXT) === false) {
            $this->warn(_t('FERME_ROBOTS_NOT_WRITTEN') . ' ' . $destfolder . 'robots.txt');
        }
    }

    private function writeWikiConfig(string $destfolder, array $config): void
    {
        $configCode = "<?php\n// wakka.config.php " . _t('CREATED') . ' ' . date('Y-m-d H:i:s') . "\n// " .
            _t('DONT_CHANGE_YESWIKI_VERSION_MANUALLY') . " !\n\n\$wakkaConfig = ";
        $configCode .= var_export($config, true) . ";\n?>";

        if ($fp = @fopen($destfolder . 'wakka.config.php', 'w')) {
            fwrite($fp, $configCode);
            fclose($fp);
        } else {
            throw new \Exception('Ecriture du fichier de configuration impossible');
        }
    }

    private function createDbConnection(): \mysqli
    {
        $link = mysqli_connect(
            $this->wiki->config['mysql_host'],
            $this->wiki->config['mysql_user'],
            $this->wiki->config['mysql_password'],
            $this->wiki->config['mysql_database'],
            isset($this->wiki->config['mysql_port']) ? $this->wiki->config['mysql_port'] : ini_get('mysqli.default_port')
        );
        mysqli_set_charset($link, 'utf8mb4');

        if (mysqli_character_set_name($link) != 'utf8mb4') {
            mysqli_query($link, 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
        }

        return $link;
    }

    private function createWikiDatabase(\mysqli $link, string $prefix, array $replacements, string $model): string
    {
        $notExistingTables = array_filter(
            WikiDatabase::everyTable(),
            function ($tableName) use ($link, $prefix) {
                return mysqli_num_rows(mysqli_query($link, "SHOW TABLES LIKE '$prefix$tableName'")) === 0;
            }
        );

        $modelFile = $model === 'default-content'
            ? 'setup/sql/default-content.sql'
            : $this->config->modelDir($model) . '/default-content.sql';

        mysqli_begin_transaction($link);
        mysqli_autocommit($link, false);
        try {
            $sqlReport = $this->runSqlFile($link, 'setup/sql/create-tables.sql', $replacements) . '<hr />';
            if ($model !== 'default-content') {
                $this->createFormsTableOfAnOlderModel($link, $prefix, $modelFile);
            }
            $sqlReport .= $this->runSqlFile($link, $modelFile, $replacements);
        } catch (\Throwable $th) {
            $this->resetSQLTransactionWhenError($link, $notExistingTables, $prefix);
            throw $th;
        }
        mysqli_commit($link);
        mysqli_autocommit($link, true);

        return $sqlReport;
    }

    // Gives a model saved before forms were pages the table it fills, which the new wiki's migrations turn into pages and drop
    private function createFormsTableOfAnOlderModel(\mysqli $link, string $prefix, string $modelFile): void
    {
        $formsTable = WikiDatabase::FORMS_TABLE_BEFORE_PAGES;
        $sql = (string)@file_get_contents($modelFile);
        if (!preg_match_all('/INSERT INTO `\{\{prefix\}\}' . $formsTable . '`\s*\(([^)]*)\)/i', $sql, $inserts)) {
            return;
        }
        $table = mysqli_real_escape_string($link, $prefix . $formsTable);
        mysqli_query($link, sprintf(self::FORMS_TABLE, $table));
        preg_match_all('/`(bn_\w+)`/', implode(',', $inserts[1]), $columns);
        foreach (array_unique($columns[1]) as $column) {
            $exists = mysqli_query($link, "SHOW COLUMNS FROM `$table` LIKE '" . mysqli_real_escape_string($link, $column) . "'");
            if ($exists !== false && mysqli_num_rows($exists) === 0) {
                mysqli_query($link, "ALTER TABLE `$table` ADD COLUMN `$column` text DEFAULT NULL");
            }
        }
    }

    private function resetSQLTransactionWhenError($link, $notExistingTables, $prefix): void
    {
        mysqli_rollback($link);
        mysqli_autocommit($link, true);
        foreach ($notExistingTables as $tableName) {
            try {
                if (
                    mysqli_num_rows(mysqli_query($link, "SHOW TABLES LIKE \"$prefix$tableName\";")) !== 0
                    && mysqli_num_rows(mysqli_query($link, "SELECT * FROM `$prefix$tableName`;")) === 0
                ) {
                    mysqli_query($link, "DROP TABLE IF EXISTS `$prefix$tableName`;");
                }
            } catch (\Throwable $th2) {
            }
        }
    }

    public function runSqlFile($dblink, $sqlFile, $replacements = [])
    {
        $sqlReport = '<h4>' . _t('FERME_REPORT') . ' ' . $sqlFile . '</h4>';
        if (!$sql = file_get_contents($sqlFile)) {
            throw new \Exception(_t('SQL_FILE_NOT_FOUND') . ' "' . $sqlFile . '".');
        }

        foreach ($replacements as $keyword => $replace) {
            $sql = str_replace('{{' . $keyword . '}}', mysqli_real_escape_string($dblink, $replace), $sql);
        }

        $index = 1;
        if (!mysqli_multi_query($dblink, $sql)) {
            throw new \Exception(str_replace(['{num}', '{file}', '{errorMsg}'], [$index, $sqlFile, mysqli_error($dblink)], _t('FERME_INSERTION_ERROR')));
        }
        $sqlReport .= $this->insertionReport($index, mysqli_affected_rows($dblink));

        while (mysqli_more_results($dblink)) {
            $index++;
            if (!mysqli_next_result($dblink)) {
                throw new \Exception(str_replace(['{num}', '{file}', '{errorMsg}'], [$index, $sqlFile, mysqli_error($dblink)], _t('FERME_INSERTION_ERROR')));
            }
            $sqlReport .= $this->insertionReport($index, mysqli_affected_rows($dblink));
        }

        return $sqlReport;
    }

    private function insertionReport(int $index, int $rows): string
    {
        return str_replace(['{num}', '{nbRows}'], [$index, $rows], _t('FERME_INSERTION')) . '<br/>';
    }

    private function reportMigration(array $errors): void
    {
        if (empty($errors)) {
            return;
        }

        $message = _t('FERME_MIGRATION_FAILED') . '<br /><pre>' . htmlspecialchars(implode("\n", $errors)) . '</pre>';
        if (function_exists('flash')) {
            flash($message, 'danger');
        } else {
            $this->wiki->SetMessage($message);
        }
    }

    private function warn(string $message): void
    {
        if (function_exists('flash')) {
            flash($message, 'warning');
        } else {
            $this->wiki->SetMessage($message);
        }
    }

    private function reportSql(string $sqlReport): void
    {
        if (empty($_GET['debug']) && $this->wiki->config['debug'] != 'yes') {
            return;
        }

        if (function_exists('flash')) {
            flash($sqlReport, 'success');
        } else {
            $this->wiki->SetMessage($sqlReport);
        }
    }

    private function createFarmUser(array $entry, string $fieldName): void
    {
        if ($this->wiki->LoadUser($entry[$fieldName . '_wikiname'])) {
            throw new WikiCreationException(_t('FERME_USER_TAKEN_1') . ' ' . $entry[$fieldName . '_wikiname'] . ' ' . _t('FERME_USER_TAKEN_3'), $fieldName . '_wikiname');
        }

        $this->wiki->Query(
            'insert into ' . $this->wiki->config['table_prefix'] . 'users set ' .
                'signuptime = now(), ' .
                "name = '" . mysqli_real_escape_string($this->wiki->dblink, $entry[$fieldName . '_wikiname']) . "', " .
                "email = '" . mysqli_real_escape_string($this->wiki->dblink, $entry[$fieldName . '_email']) . "', " .
                "password = md5('" . mysqli_real_escape_string($this->wiki->dblink, $entry[$fieldName . '_password']) . "')"
        );
    }

    private function createWikiUser(\mysqli $link, string $prefix, array $entry, string $fieldName): void
    {
        $this->wiki->Query("INSERT INTO `{$prefix}users` " .
            '(`name`, `password`, `email`, `motto`, `revisioncount`, `changescount`, `doubleclickedit`, `signuptime`, `show_comments`) ' .
            "VALUES ('" . mysqli_real_escape_string($link, $entry['access-username']) . "', " .
            "md5('" . mysqli_real_escape_string($link, $entry['access-password']) . "'), " .
            "'" . $entry[$fieldName . '_email'] . "', '', '20', '50', 1, now(), 2);");
    }

    private function applyOptions(string $prefix, string $options): void
    {
        foreach (explode(',', $options) as $option) {
            $this->wiki->Query('UPDATE `' . $prefix . 'pages` SET body=CONCAT(body, "'
                . $this->wiki->config['yeswiki-farm-options'][$option]['content'] . '") WHERE tag="'
                . $this->wiki->config['yeswiki-farm-options'][$option]['page'] . '" AND latest="Y";');
        }
    }

    private function createGroup(string $prefix, array $entry): void
    {
        if (
            !isset($this->wiki->config['yeswiki-farm-group'])
            || !is_array($this->wiki->config['yeswiki-farm-group'])
        ) {
            return;
        }

        $groupName = $this->wiki->config['yeswiki-farm-group']['groupname'];
        $resource = GROUP_PREFIX . $groupName;
        $tripletable = $prefix . 'triples';

        $this->wiki->Query('DELETE FROM `' . $tripletable . '` WHERE `resource`="' . $resource
            . '" and `property`="' . WIKINI_VOC_ACLS_URI . '";');

        $users = $entry[$this->wiki->config['yeswiki-farm-group']['group_members_field']];
        $this->wiki->Query('INSERT INTO `' . $tripletable . '` (`resource`, `property`, `value`)'
            . ' VALUES (\'' . $resource . '\', \'' . WIKINI_VOC_ACLS_URI . '\', \''
            . implode("\n", explode(',', $users)) . '\');');
    }
}
