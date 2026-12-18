<?php

namespace YesWiki\Ferme\Service;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use YesWiki\Wiki;

/**
 * Asks the web server whether it serves what a wiki borrows through a symbolic link.
 */
class SymlinkProbe
{
    public const LENT_FOLDER = 'styles';
    public const LENT_FILE = 'yeswiki-base.css';
    private const CONTROL = 'control.css';
    private const TIMEOUT = 5;

    private $wiki;
    private $config;
    private $files;
    private $client;
    private $refusals = [];

    public function __construct(Wiki $wiki, FarmConfig $config, FileSystem $files)
    {
        $this->wiki = $wiki;
        $this->config = $config;
        $this->files = $files;
    }

    /** Replace the HTTP client. The farm uses the default, tests use their own. */
    public function useClient(HttpClientInterface $client): void
    {
        $this->client = $client;
    }

    /**
     * The entries to link from this source: all those configured, or only those the farm cannot copy when links are refused.
     *
     * @return array<int,string>
     */
    public function linkable(string $source): array
    {
        $entries = $this->wiki->config['yeswiki_symlinked_files'] ?? [];
        if (!is_array($entries) || $entries === []) {
            return [];
        }

        $copyable = array_intersect($entries, $this->wiki->config['yeswiki_files'] ?? []);

        return $copyable !== [] && $this->refuses($source)
            ? array_values(array_diff($entries, $copyable))
            : array_values($entries);
    }

    /** True only when the server serves a plain file and refuses a linked one beside it. A failed test proves nothing. */
    public function refuses(string $source): bool
    {
        $source = rtrim($source, DIRECTORY_SEPARATOR);

        return $this->refusals[$source] ??= $this->probe($source);
    }

    private function probe(string $source): bool
    {
        $root = $this->config->rootUrl();
        $lent = $source . DIRECTORY_SEPARATOR . self::LENT_FOLDER;
        if ($root === '' || !is_file($lent . DIRECTORY_SEPARATOR . self::LENT_FILE)) {
            return false;
        }

        $name = 'ferme-probe-' . bin2hex(random_bytes(8));
        $dir = $this->config->basePath() . DIRECTORY_SEPARATOR . $name;
        if (!@mkdir($dir, 0755)) {
            return false;
        }

        try {
            if (@file_put_contents($dir . DIRECTORY_SEPARATOR . self::CONTROL, "/* probe */\n") === false
                || !@$this->files->link($lent, $dir . DIRECTORY_SEPARATOR . self::LENT_FOLDER)) {
                return false;
            }

            $url = rtrim($root, '/') . '/' . $name . '/';

            return $this->status($url . self::CONTROL) === 200
                && in_array($this->status($url . self::LENT_FOLDER . '/' . self::LENT_FILE), [403, 404], true);
        } finally {
            $this->files->remove($dir);
        }
    }

    private function status(string $url): int
    {
        try {
            $this->client ??= HttpClient::create();

            return $this->client->request('GET', $url, ['timeout' => self::TIMEOUT, 'max_duration' => 2 * self::TIMEOUT])->getStatusCode();
        } catch (\Throwable $throwable) {
            return 0;
        }
    }
}
