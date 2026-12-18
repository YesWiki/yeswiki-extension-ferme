<?php

namespace YesWiki\Ferme;

use Tamtamchik\SimpleFlash\Flash;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Core\Controller\CsrfTokenController;
use YesWiki\Core\YesWikiHandler;
use YesWiki\Ferme\Exception\FolderBusyException;
use YesWiki\Ferme\Exception\WikiStatsException;
use YesWiki\Ferme\Service\FarmService;
use YesWiki\Ferme\Service\StatsPresenter;
use YesWiki\Ferme\Service\WikiStats;
use YesWiki\Ferme\Service\WikiStatsStore;

/** Deleting a farm entry deletes its wiki: this says what is about to go, offers to delete the owner's account, and deletes once confirmed. */
class __DeletePageHandler extends YesWikiHandler
{
    public function run()
    {
        $tag = $this->wiki->GetPageTag();
        $entryManager = $this->wiki->services->get(EntryManager::class);
        if (!$entryManager->isEntry($tag)) {
            return '';
        }

        $entry = $entryManager->getOne($tag);
        $farmId = (string)($this->wiki->config['bazar_farm_id'] ?? '1100');
        if (empty($entry) || (string)($entry['id_typeannonce'] ?? '') !== $farmId) {
            return '';
        }

        $userCanDelete = $this->wiki->UserIsAdmin() || $this->wiki->UserIsOwner();
        if (!empty($_GET['confirme']) && $_GET['confirme'] == 'oui' && $userCanDelete) {
            try {
                if ($this->wiki->services->get(CsrfTokenController::class)->checkToken('main', 'POST', 'csrf-token', false)) {
                    $withOwner = $this->wiki->UserIsAdmin() && !empty($_POST['delete_owner']);
                    $account = $this->wiki->services->get(FarmService::class)->deleteWikiFromEntry($tag, $withOwner);
                    if ($account !== null) {
                        Flash::info($account);
                    }
                }
            } catch (FolderBusyException $busy) {
                return '<div class="alert alert-warning">' . htmlspecialchars($busy->getMessage()) . '</div>';
            } catch (\Throwable $th) {
                return '<div class="alert alert-danger">' . htmlspecialchars($th->getMessage()) . '</div>';
            }

            return '';
        }

        return $userCanDelete ? $this->warn($tag, $entry) : '';
    }

    /** The warning shown above the confirmation, with the wiki's numbers and the owner's account. */
    private function warn(string $tag, array $entry): string
    {
        $folder = (string)($entry['bf_dossier-wiki'] ?? '');
        if ($folder === '') {
            return '';
        }

        $farm = $this->wiki->services->get(FarmService::class);
        $presenter = $this->wiki->services->get(StatsPresenter::class);

        $stored = $this->wiki->services->get(WikiStatsStore::class)->read($folder);
        $fresh = $stored === null ? $this->measureNow($folder) : ['stats' => $stored, 'error' => null];
        $stats = $fresh['stats'];
        $disk = $stats === null ? 0 : (int)($stats['filesBytes'] ?? 0) + (int)($stats['customBytes'] ?? 0) + (int)($stats['privateBytes'] ?? 0);

        return $this->render('@ferme/delete-wiki-warning.twig', [
            'measuredNow' => $stored === null && $stats !== null,
            'unreadable' => $fresh['error'],
            'folder' => $folder,
            'title' => (string)($entry['bf_titre'] ?? $folder),
            'url' => rtrim((string)($this->wiki->config['yeswiki-farm-root-url'] ?? ''), '/') . '/' . $folder . '/',
            'referent' => (string)($entry['bf_referent'] ?? ''),
            'mail' => (string)($entry['bf_mail'] ?? ''),
            'stats' => $stats,
            'disk' => $presenter->size($disk),
            'lastActivity' => $stats === null ? '' : $presenter->age($stats['lastActivity'] ?? null),
            'alsoClaimedBy' => $farm->entriesClaiming($folder, $tag),
            'asleep' => $farm->wikiIsAsleep($folder),
            'owner' => $this->wiki->UserIsAdmin() ? (string)($entry['owner'] ?? '') : '',
        ]);
    }

    /** Count a wiki never measured yet, without storing it since it is about to go. */
    private function measureNow(string $folder): array
    {
        try {
            return ['stats' => $this->wiki->services->get(WikiStats::class)->compute($folder), 'error' => null];
        } catch (WikiStatsException $exception) {
            return ['stats' => null, 'error' => $exception->getReason()];
        } catch (\Throwable $throwable) {
            return ['stats' => null, 'error' => $throwable->getMessage()];
        }
    }
}
