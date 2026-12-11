activitypub.panel.Home = function (config) {
    config = config || {};
    Ext.apply(config, {
        border: false,
        baseCls: 'modx-formpanel',
        cls: 'container',
        items: [
            {
                html: '<h2>' + _('activitypub.home.page_title') + '</h2>',
                border: false,
                cls: 'modx-page-header'
            },
            {
                xtype: 'activitypub-queue-banner'
            },
            {
                xtype: 'modx-tabs',
                cls: 'activitypub-manager-tabs',
                defaults: {
                    border: false,
                    autoHeight: true
                },
                border: true,
                activeItem: 0,
                hideMode: 'offsets',
                items: [
                    {
                        title: _('activitypub.manage.actor'),
                        layout: 'form',
                        items: [
                            {
                                html: _('activitypub.manage.actor_desc'),
                                cls: 'panel-desc'
                            },
                            {
                                xtype: 'activitypub-grid-actor',
                                cls: 'main-wrapper activitypub-manager-grid',
                                preventRender: true
                            }
                        ]
                    },
                    {
                        title: _('activitypub.manage.follower'),
                        layout: 'form',
                        items: [
                            {
                                html: _('activitypub.manage.follower_desc'),
                                cls: 'panel-desc'
                            },
                            {
                                xtype: 'activitypub-grid-follower',
                                cls: 'main-wrapper activitypub-manager-grid',
                                preventRender: true
                            }
                        ]
                    },
                    {
                        title: _('activitypub.manage.inbound'),
                        layout: 'form',
                        items: [
                            {
                                html: _('activitypub.manage.inbound_desc'),
                                cls: 'panel-desc'
                            },
                            {
                                xtype: 'activitypub-grid-inbound',
                                cls: 'main-wrapper activitypub-manager-grid',
                                preventRender: true
                            }
                        ]
                    },
                    {
                        title: _('activitypub.manage.activity'),
                        layout: 'form',
                        items: [
                            {
                                html: _('activitypub.manage.activity_desc'),
                                cls: 'panel-desc'
                            },
                            {
                                xtype: 'activitypub-grid-activity',
                                cls: 'main-wrapper activitypub-manager-grid',
                                preventRender: true
                            }
                        ]
                    },
                    {
                        title: _('activitypub.manage.remote'),
                        layout: 'form',
                        items: [
                            {
                                html: _('activitypub.manage.remote_desc'),
                                cls: 'panel-desc'
                            },
                            {
                                xtype: 'activitypub-grid-remote',
                                cls: 'main-wrapper activitypub-manager-grid',
                                preventRender: true
                            }
                        ]
                    }
                ]
            }
        ]
    });
    activitypub.panel.Home.superclass.constructor.call(this, config);
};

Ext.extend(activitypub.panel.Home, MODx.Panel);
Ext.reg('activitypub-panel-home', activitypub.panel.Home);
