<?php

namespace MatDave\ActivityPub\Controllers;

use MatDave\ActivityPub\Processors\Account\GetSummary;
use MatDave\ActivityPub\Processors\Credential\Get as CredentialGet;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Permissions;
use MatDave\ActivityPub\Utils\StatusContent;

/**
 * The self-service My ActivityPub page. It is a separate manager action, not
 * a tab of the admin page: its menu entry and this controller both require
 * activitypub_account. Moderator tools additionally require
 * activitypub_moderate_inbound.
 */
class Account extends Base
{
    /** the actor/prefs payload handed to the page JS */
    private array $account = [];

    public function checkPermissions(): bool
    {
        return Permissions::has($this->modx, Permissions::ACCOUNT);
    }

    public function process(array $scriptProperties = []): void
    {
        $actor = Permissions::accountActor($this->modx);
        $userId = (int)($this->modx->user?->get('id') ?? 0);
        $summary = GetSummary::build($this->modx, $actor, $userId);

        $this->account = [
            'actor' => $summary['actor'],
            'actorId' => $summary['actor']['id'] ?? null,
            'actorName' => $summary['actor']['username'] ?? null,
            'maxLength' => StatusContent::MAX_LENGTH,
            'audiences' => self::audiences($this->modx),
            'prefs' => $summary['prefs'],
            'counts' => $summary['counts'],
            'raw' => $summary['raw'],
            'pending_followers' => $summary['pending_followers'],
            'can_create_actor' => $summary['can_create_actor'],
            'credential' => CredentialGet::build($this->modx, $actor),
        ];
    }

    /**
     * The audience options of the status composer, with their labels resolved
     * server-side. The page never hardcodes an id or a label.
     *
     * @return list<array{value: string, label: string}>
     */
    private static function audiences(\MODX\Revolution\modX $modx): array
    {
        $options = [];
        foreach (Service::AUDIENCES as $audience) {
            $options[] = [
                'value' => $audience,
                'label' => (string)$modx->lexicon('activitypub.status.audience_' . $audience),
            ];
        }
        return $options;
    }

    public function getPageTitle(): string
    {
        return $this->modx->lexicon('activitypub.account.page_title');
    }

    public function loadCustomCssJs(): void
    {
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/payload/window.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/actor/window.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/actor/rename.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/account/notifications.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/account/grids.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/account/posts.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/account/profile.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/account/credential.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/account/moderation.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/inbound/reports.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/inbound/grid.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/remote/grid.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/account/panel.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/sections/account.js');

        $this->addHtml(
            '
            <script type="text/javascript">
                Ext.onReady(function() {
                    activitypub.config.account = ' . $this->modx->toJSON($this->account) . ';
                    activitypub.config.canModerateInbound = ' . (
                        Permissions::has($this->modx, Permissions::MODERATE_INBOUND) ? 'true' : 'false'
                    ) . ';
                    activitypub.config.canViewInbound = ' . (
                        Permissions::has($this->modx, Permissions::VIEW_INBOUND) ? 'true' : 'false'
                    ) . ';
                    activitypub.config.canViewOutbound = ' . (
                        Permissions::has($this->modx, Permissions::VIEW_OUTBOUND) ? 'true' : 'false'
                    ) . ';
                    activitypub.config.canPublish = ' . (
                        Permissions::has($this->modx, Permissions::PUBLISH) ? 'true' : 'false'
                    ) . ';
                    MODx.load({ xtype: "activitypub-page-account" });
                });
            </script>
        '
        );
    }

    public function getTemplateFile(): string
    {
        return $this->activitypub->getOption('templatesPath') . 'ext.tpl';
    }
}
