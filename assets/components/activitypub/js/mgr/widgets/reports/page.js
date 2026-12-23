activitypub.panel.Reports = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        border: false,
        baseCls: 'modx-formpanel',
        cls: 'container',
        items: [
            {
                html: '<h2>' + Ext.util.Format.htmlEncode(_('activitypub.moderation.reports_menu')) + '</h2>',
                border: false,
                cls: 'modx-page-header'
            },
            {
                xtype: 'panel',
                cls: 'x-tab-panel-body',
                style: {
                    margin: '1rem 0'
                },
                items: [
                    {
                        html: Ext.util.Format.htmlEncode(_('activitypub.moderation.reports_desc')),
                        cls: 'panel-desc'
                    },
                    {
                        xtype: 'activitypub-grid-reports',
                        cls: 'main-wrapper activitypub-manager-grid',
                    }
                ]
            }
        ]
    });
    activitypub.panel.Reports.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.panel.Reports, MODx.Panel);
Ext.reg('activitypub-panel-reports', activitypub.panel.Reports);

activitypub.page.Reports = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        components: [{ xtype: 'activitypub-panel-reports', renderTo: 'custom-ext-panel-div' }]
    });
    activitypub.page.Reports.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.page.Reports, MODx.Component);
Ext.reg('activitypub-page-reports', activitypub.page.Reports);