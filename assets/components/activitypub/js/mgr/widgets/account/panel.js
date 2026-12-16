// The My ActivityPub page: the actor header, the review box and the three
// self-service grids. The actor and preferences arrive in
// activitypub.config.account (set by Controllers\Account); the counts are
// fetched by the review box on render.
activitypub.account = activitypub.account || {};

activitypub.account.buildActorHtml = function (account) {
    var actor = account.actor || null;
    if (!actor) {
        return '<p class="panel-desc">' +
            Ext.util.Format.htmlEncode(_(
                account.can_create_actor
                    ? 'activitypub.account.no_actor_create'
                    : 'activitypub.account.no_actor'
            )) +
            '</p>';
    }
    var uri = Ext.util.Format.htmlEncode(actor.uri || '');
    return '<p><strong>' + Ext.util.Format.htmlEncode(actor.username || '') + '</strong>' +
        (uri !== ''
            ? ' &nbsp;&middot;&nbsp; <span style="color: #666;">' +
                Ext.util.Format.htmlEncode(_('activitypub.account.actor_uri')) + ':</span> ' +
                '<a href="' + uri + '" target="_blank" rel="noopener">' + uri + '</a>'
            : '') +
        '</p>';
};

activitypub.account.show = function (type) {
    var tabs = Ext.getCmp('activitypub-account-tabs');
    if (!tabs) {
        return;
    }
    if (type === 'follow') {
        tabs.setActiveTab(1);
        var followers = Ext.getCmp('activitypub-account-follower-grid');
        if (followers) {
            followers.getStore().baseParams.approved = '0';
            followers.getBottomToolbar().changePage(1);
        }
        return;
    }
    tabs.setActiveTab(2);
    var inbound = Ext.getCmp('activitypub-account-inbound-grid');
    if (inbound) {
        inbound.setTypeFilter(type);
    }
};

activitypub.account.refresh = function () {
    var review = Ext.getCmp('activitypub-account-review');
    if (review) {
        review.loadSummary();
    }
};

activitypub.account.markAllRead = function () {
    MODx.Ajax.request({
        url: activitypub.config.connectorUrl,
        params: {
            action: 'MatDave\\ActivityPub\\Processors\\Account\\MarkSeen',
            types: 'all'
        },
        listeners: {
            success: {
                fn: function () {
                    activitypub.account.refresh();
                }
            }
        }
    });
};

activitypub.account.updateActorState = function (actor) {
    if (!actor) {
        return;
    }
    activitypub.config.account.actor = actor;
    var warning = Ext.getCmp('activitypub-account-deleted-warning');
    if (warning) {
        if (actor.deleted) {
            warning.show();
        } else {
            warning.hide();
        }
    }
};

activitypub.panel.Account = function (config) {
    config = config || {};
    var account = activitypub.config.account || {};
    var actor = account.actor || null;
    var items = [
        {
            html: '<h2>' + _('activitypub.account.page_title') + '</h2>' +
                activitypub.account.buildActorHtml(account),
            border: false,
            cls: 'modx-page-header'
        }
    ];

    if (!actor && account.can_create_actor) {
        items.push({
            xtype: 'button',
            text: _('activitypub.account.create_actor'),
            handler: function () {
                var win = MODx.load({
                    xtype: 'activitypub-window-actor',
                    isUpdate: false,
                    listeners: {
                        success: {
                            fn: function () {
                                location.reload();
                            }
                        }
                    }
                });
                win.show();
            }
        });
    }

    if (actor) {
        if (actor.deleted) {
            items.push({
                xtype: 'panel',
                id: 'activitypub-account-deleted-warning',
                border: false,
                cls: 'panel-desc',
                html: '<p style="padding: 8px 12px; border: 1px solid #e0b252; background: #fff8e1; color: #8a6d3b;">' +
                    Ext.util.Format.htmlEncode(_('activitypub.account.deleted')) +
                    '</p>'
            });
        } else {
            items.push({
                xtype: 'button',
                text: _('activitypub.actor.rename'),
                handler: function () {
                    activitypub.renameActor(
                        {id: actor.id, username: actor.username},
                        null,
                        function () {
                            location.reload();
                        }
                    );
                }
            });
        }
        items.push({
            xtype: 'modx-tabs',
            id: 'activitypub-account-tabs',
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
                    title: _('activitypub.account.tab_activity'),
                    layout: 'form',
                    items: [
                        {
                            html: _('activitypub.account.tab_activity_desc'),
                            cls: 'panel-desc'
                        },
                        {
                            xtype: 'activitypub-account-activity-grid',
                            cls: 'main-wrapper activitypub-manager-grid'
                        }
                    ]
                },
                {
                    title: _('activitypub.account.tab_followers'),
                    layout: 'form',
                    items: [
                        {
                            html: _('activitypub.account.tab_followers_desc'),
                            cls: 'panel-desc'
                        },
                        {
                            xtype: 'activitypub-account-follower-grid',
                            cls: 'main-wrapper activitypub-manager-grid',
                            readOnly: actor.deleted === true
                        }
                    ]
                },
                {
                    title: _('activitypub.account.tab_inbound'),
                    layout: 'form',
                    items: [
                        {
                            html: _('activitypub.account.tab_inbound_desc'),
                            cls: 'panel-desc'
                        },
                        {
                            xtype: 'activitypub-account-inbound-grid',
                            cls: 'main-wrapper activitypub-manager-grid'
                        }
                    ]
                },
                {
                    title: _('activitypub.status.tab_posts'),
                    layout: 'form',
                    items: [
                        {
                            xtype: 'activitypub-account-posts'
                        }
                    ]
                },
                {
                    title: 'Notification Preferences',
                    layout: 'form',
                    items: [
                        {
                            xtype: 'activitypub-account-review',
                            prefs: account.prefs || {}
                        }
                    ]
                },
                {
                    title: _('activitypub.credential.tab'),
                    layout: 'form',
                    items: [
                        {
                            xtype: 'activitypub-account-linked',
                            summary: account.credential || {}
                        }
                    ]
                }
            ]
        });
    }

    Ext.apply(config, {
        border: false,
        baseCls: 'modx-formpanel',
        cls: 'container',
        items: items
    });
    activitypub.panel.Account.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.panel.Account, MODx.Panel);
Ext.reg('activitypub-panel-account', activitypub.panel.Account);
