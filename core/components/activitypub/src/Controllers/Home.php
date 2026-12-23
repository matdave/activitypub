<?php

namespace MatDave\ActivityPub\Controllers;

class Home extends Base
{
    /** the actor outbound Likes/Boosts default to: the site actor */
    private ?\MatDave\ActivityPub\Model\Actor $siteActor = null;

    public function checkPermissions(): bool
    {
        return \MatDave\ActivityPub\Utils\Permissions::has(
            $this->modx,
            \MatDave\ActivityPub\Utils\Permissions::ADMIN
        );
    }

    public function process(array $scriptProperties = []): void
    {
        // the Remote tab's actor combo defaults to the site actor; a missing
        // actor (fresh install, tables not ready) leaves the combo empty
        $this->siteActor = $this->activitypub?->ensureSiteActor();
    }

    public function getPageTitle(): string
    {
        return $this->modx->lexicon('activitypub.home.page_title');
    }

    public function loadCustomCssJs(): void
    {
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/actor/grid.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/actor/window.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/actor/rename.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/follower/grid.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/inbound/reports.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/inbound/grid.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/activity/grid.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/remote/grid.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/payload/window.js');

        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/home/banner.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/home/panel.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/sections/home.js');

        $this->addHtml(
            '
            <script type="text/javascript">
                Ext.onReady(function() {
                    activitypub.config.siteActor = ' . $this->modx->toJSON([
                        'id' => $this->siteActor ? (int)$this->siteActor->get('id') : 0,
                        'username' => (string)($this->siteActor ? $this->siteActor->get('username') : ''),
                    ]) . ';
                    activitypub.config.canModerateInbound = ' . (
                        \MatDave\ActivityPub\Utils\Permissions::has($this->modx, \MatDave\ActivityPub\Utils\Permissions::MODERATE_INBOUND) ? 'true' : 'false'
                    ) . ';
                    activitypub.config.canModerateOutbound = ' . (
                        \MatDave\ActivityPub\Utils\Permissions::has($this->modx, \MatDave\ActivityPub\Utils\Permissions::MODERATE_OUTBOUND) ? 'true' : 'false'
                    ) . ';
                    MODx.load({ xtype: "activitypub-page-home"});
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