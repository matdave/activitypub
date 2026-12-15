activitypub.page.Account = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        components: [
            {
                xtype: 'activitypub-panel-account',
                renderTo: 'custom-ext-panel-div'
            }
        ]
    });
    activitypub.page.Account.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.page.Account, MODx.Component);
Ext.reg('activitypub-page-account', activitypub.page.Account);
