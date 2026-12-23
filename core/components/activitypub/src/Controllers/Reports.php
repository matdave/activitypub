<?php

namespace MatDave\ActivityPub\Controllers;

use MatDave\ActivityPub\Utils\Permissions;

class Reports extends Base
{
    public function checkPermissions(): bool
    {
        return Permissions::has($this->modx, Permissions::MODERATE_INBOUND);
    }

    public function getPageTitle(): string
    {
        return $this->modx->lexicon('activitypub.moderation.reports_menu');
    }

    public function loadCustomCssJs(): void
    {
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/inbound/reports.js');
        $this->addJavascript($this->activitypub->getOption('jsUrl') . 'mgr/widgets/reports/page.js');
        $this->addHtml('
            <script type="text/javascript">
                Ext.onReady(function() {
                    MODx.load({ xtype: "activitypub-page-reports" });
                });
            </script>
        ');
    }

    public function getTemplateFile(): string
    {
        return $this->activitypub->getOption('templatesPath') . 'ext.tpl';
    }
}