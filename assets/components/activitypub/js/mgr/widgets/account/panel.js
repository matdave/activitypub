// The My ActivityPub page shell: actor header, notification counts box and
// the main tabs (Activity, Interactions, Posts, Followers, Remote — with
// activitypub_view_outbound —, Moderation, Configuration); Moderation and Configuration hold vertical tabs. The actor and preferences arrive in
// activitypub.config.account (set by Controllers\Account); the counts are
// fetched by the notification box on render.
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
        tabs.setActiveTab('activitypub-account-tab-followers');
        var followers = Ext.getCmp('activitypub-account-followers-grid');
        if (followers) {
            followers.getStore().baseParams.approved = '0';
            followers.getBottomToolbar().changePage(1);
        }
        return;
    }
    tabs.setActiveTab('activitypub-account-tab-interactions');
    var interactions = Ext.getCmp('activitypub-account-interactions-grid');
    if (interactions) {
        interactions.setTypeFilter(type);
    }
};

activitypub.account.refresh = function () {
    var counts = Ext.getCmp('activitypub-account-notification-counts');
    if (counts) {
        counts.loadSummary();
    }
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
        },
        {
            xtype: 'activitypub-account-notification-counts',
            id: 'activitypub-account-notification-counts'
        }
    ];

    if (!actor && activitypub.config.canModerateInbound) {
        // the Moderation tab needs an actor; a moderator without one keeps
        // the moderator tools on the page itself
        items.push({
            xtype: 'panel',
            title: _('activitypub.moderation.review_tools'),
            border: false,
            items: activitypub.account.moderatorTools()
        });
    }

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
        }
        items.push({
            xtype: 'modx-tabs',
            style: {
                marginTop: "10px"
            },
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
                    id: 'activitypub-account-tab-activity',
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
                    id: 'activitypub-account-tab-interactions',
                    title: _('activitypub.account.tab_interactions'),
                    layout: 'form',
                    items: [
                        {
                            html: _('activitypub.account.tab_interactions_desc'),
                            cls: 'panel-desc'
                        },
                        {
                            xtype: 'activitypub-account-interactions-grid',
                            cls: 'main-wrapper activitypub-manager-grid'
                        }
                    ]
                },
                {
                    id: 'activitypub-account-tab-posts',
                    title: _('activitypub.account.tab_posts'),
                    layout: 'form',
                    items: [
                        {
                            xtype: 'activitypub-account-posts'
                        }
                    ]
                },
                {
                    id: 'activitypub-account-tab-followers',
                    title: _('activitypub.account.tab_followers'),
                    layout: 'form',
                    items: [
                        {
                            html: _('activitypub.account.tab_followers_desc'),
                            cls: 'panel-desc'
                        },
                        {
                            xtype: 'activitypub-account-followers-grid',
                            cls: 'main-wrapper activitypub-manager-grid',
                            readOnly: actor.deleted === true
                        }
                    ]
                },
                activitypub.config.canViewOutbound ? {
                    id: 'activitypub-account-tab-remote',
                    title: _('activitypub.manage.remote'),
                    layout: 'form',
                    items: [
                        {
                            html: _('activitypub.account.tab_remote_desc'),
                            cls: 'panel-desc'
                        },
                        {
                            // own: the server pins every request to this actor
                            xtype: 'activitypub-grid-remote',
                            cls: 'main-wrapper activitypub-manager-grid',
                            own: true,
                            canPublish: activitypub.config.canPublish === true && actor.deleted !== true,
                            preventRender: true
                        }
                    ]
                } : null,
                {
                    id: 'activitypub-account-tab-moderation',
                    title: _('activitypub.moderation.account_tab'),
                    layout: 'form',
                    items: [
                        {
                            xtype: 'activitypub-account-moderation'
                        }
                    ]
                },
                {
                    id: 'activitypub-account-tab-config',
                    title: '<div ext:qtip="' + _('activitypub.account.tab_config') + '" class="icon icon-cog"></div>',
                    layout: 'form',
                    items: [
                        {
                            xtype: 'modx-vtabs',
                            items: [
                                (!actor.deleted) ? {
                                    title: _('activitypub.account.tab_profile'),
                                    items: [
                                        {
                                            xtype: 'activitypub-account-profile',
                                            actor: actor
                                        }
                                    ]
                                } : {},
                                {
                                    title: _('activitypub.account.tab_notifications'),
                                    items: [
                                        {
                                            html: _('activitypub.account.tab_notifications_desc'),
                                            cls: 'panel-desc'
                                        },
                                        {
                                            layout: 'form',
                                            cls: 'main-wrapper',
                                            items: [
                                                {
                                                    xtype: 'activitypub-account-notifications',
                                                    prefs: account.prefs || {}
                                                }
                                            ]
                                        }
                                    ]
                                },
                                {
                                    title: _('activitypub.account.tab_linked'),
                                    items: [
                                        {
                                            html: _('activitypub.account.tab_linked_desc'),
                                            cls: 'panel-desc'
                                        },
                                        {
                                            layout: 'form',
                                            cls: 'main-wrapper',
                                            items: [
                                                {
                                                    xtype: 'activitypub-account-credential',
                                                    summary: account.credential || {}
                                                }
                                            ]
                                        }
                                    ]
                                }
                            ]
                        }
                    ]
                }
            ].filter(Boolean)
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
