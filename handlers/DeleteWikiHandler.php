<?php

namespace YesWiki\Ferme\Handler;

use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use YesWiki\Content\Service\DeletionRedirect;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Core\YesWikiHandler;
use YesWiki\Ferme\Service\FarmConfig;
use YesWiki\Ferme\Service\WikiRemover;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\CsrfTokenChecker;
use YesWiki\Kernel\Performable\RegisteredHandler;
use YesWiki\Kernel\Service\FlashMessageService;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\Redirector;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\TemplateEngine;

/** `/EntryTag/deletewiki`: asks to confirm, then deletes a farm entry's wiki, its entry and, when ticked, the account that owned it. */
class DeleteWikiHandler extends YesWikiHandler implements RegisteredHandler
{
    public static function performableName(): string
    {
        return 'deletewiki';
    }

    public function run(): string
    {
        $tag = $this->getService(PageContext::class)->getTag();
        $acl = $this->getService(AclService::class);
        $entryManager = $this->getService(EntryManager::class);
        $entry = $entryManager->isEntry($tag) ? $entryManager->getOne($tag, false, null, false, true) : null;
        $error = null;

        if (!$acl->isAdmin()) {
            $error = _t('FERME_UNAUTHORIZED');
        } elseif ($entry === null || (string)($entry['form_id'] ?? '') !== $this->getService(FarmConfig::class)->farmId()) {
            $error = _t('FERME_MAIL_NO_ENTRY') . ' ' . $tag;
        } elseif ($this->getRequest()->isMethod('POST')) {
            try {
                $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);
                $result = $this->getService(WikiRemover::class)->deleteMany([$tag], $this->getRequest()->request->getBoolean('delete_owner'))[0];
                if ($result['success']) {
                    $this->getService(FlashMessageService::class)->setMessage(implode(' ', array_filter([
                        _t('FERME_HOOK_DELETED') . ' ' . $tag,
                        $result['output'] ?? null,
                        $result['account'] ?? null,
                    ])));
                    $this->getService(Redirector::class)->redirect($this->getService(DeletionRedirect::class)->homeUrl());
                }
                $error = (string)($result['error'] ?? '');
            } catch (TokenNotFoundException $refused) {
                $error = $refused->getMessage();
            }
        }

        return $this->getService(TemplateEngine::class)->renderPage($this->render('@ferme/delete-wiki.twig', [
            'error' => $error,
            'entry' => $entry,
            'owner' => (string)($entry['owner'] ?? ''),
            'action' => $this->getService(UrlFormatter::class)->href('deletewiki', $tag),
            'cancel' => $this->getService(UrlFormatter::class)->href('', $tag),
            'token' => $this->getService(CsrfTokenManager::class)->getToken('main')->getValue(),
        ]));
    }
}
