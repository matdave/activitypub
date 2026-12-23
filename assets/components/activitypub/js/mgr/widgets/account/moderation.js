// The Moderation tab of the My ActivityPub page: vertical tabs, like the
// Configuration tab. Mute and Report act for the caller's own actor; the
// Moderator tools tab is only added for users with the
// activitypub_moderate_inbound permission.
activitypub.account = activitypub.account || {};

/**
 * Open the Moderation tab with a remote actor (and optionally a remote
 * activity) filled in: both the Mute and the Report forms are prefilled;
 * the Report tab opens when a target is given, the Mute tab otherwise.
 */
activitypub.account.openModeration = function (remote, target) {
    var tabs = Ext.getCmp('activitypub-account-tabs');
    if (!tabs) {
        return;
    }
    tabs.setActiveTab('activitypub-account-tab-moderation');
    var set = function (id, value) {
        var field = Ext.getCmp(id);
        if (field) {
            field.setValue(value || '');
        }
    };
    set('activitypub-moderation-remote', remote);
    set('activitypub-moderation-report-subject', remote);
    set('activitypub-moderation-target', target);
    var vtabs = Ext.getCmp('activitypub-moderation-vtabs');
    if (vtabs) {
        vtabs.setActiveTab(target ? 'activitypub-moderation-tab-report' : 'activitypub-moderation-tab-mute');
    }
};

/** Open the inbound review grid in a window. */
activitypub.account.openInboundReview = function () {
    new Ext.Window({
        title: _('activitypub.moderation.review_inbound'),
        modal: true,
        width: 1000,
        height: 500,
        layout: 'fit',
        closeAction: 'close',
        items: [{ xtype: 'activitypub-grid-inbound', autoHeight: false }]
    }).show();
};

/** The Moderator tools content, shared with the page header fallback. */
activitypub.account.moderatorTools = function () {
    return [
        {
            html: Ext.util.Format.htmlEncode(_(
                activitypub.config.canViewInbound
                    ? 'activitypub.moderation.review_all_desc'
                    : 'activitypub.moderation.review_own_desc'
            )),
            cls: 'panel-desc'
        },
        {
            layout: 'form',
            cls: 'main-wrapper',
            border: false,
            items: [
                {
                    xtype: 'button',
                    text: _('activitypub.moderation.review_inbound'),
                    handler: activitypub.account.openInboundReview
                },
                {
                    xtype: 'button',
                    text: _('activitypub.moderation.reports'),
                    style: { marginLeft: '5px' },
                    handler: function () {
                        MODx.load({ xtype: 'activitypub-window-reports' }).show();
                    }
                }
            ]
        }
    ];
};

activitypub.panel.AccountModeration = function (config) {
    config = config || {};
    var tabs = [
        {
            id: 'activitypub-moderation-tab-mute',
            title: _('activitypub.moderation.tab_mute'),
            items: [
                {
                    html: Ext.util.Format.htmlEncode(_('activitypub.moderation.mute_desc')),
                    cls: 'panel-desc'
                },
                {
                    layout: 'form',
                    cls: 'main-wrapper',
                    border: false,
                    items: [
                        {
                            xtype: 'textfield',
                            id: 'activitypub-moderation-remote',
                            fieldLabel: _('activitypub.moderation.remote'),
                            allowBlank: false,
                            maxLength: 2048,
                            anchor: '100%',
                            style: {
                                marginBottom: '10px'
                            }
                        },
                        {
                            xtype: 'button',
                            text: _('activitypub.moderation.mute'),
                            handler: function () { this.setMute(true); },
                            scope: this
                        },
                        {
                            xtype: 'button',
                            text: _('activitypub.moderation.unmute'),
                            style: { marginLeft: '5px' },
                            handler: function () { this.setMute(false); },
                            scope: this
                        }
                    ]
                }
            ]
        },
        {
            id: 'activitypub-moderation-tab-report',
            title: _('activitypub.moderation.tab_report'),
            items: [
                {
                    html: Ext.util.Format.htmlEncode(_('activitypub.moderation.report_desc')),
                    cls: 'panel-desc'
                },
                {
                    layout: 'form',
                    cls: 'main-wrapper',
                    border: false,
                    items: [
                        {
                            xtype: 'textfield',
                            id: 'activitypub-moderation-report-subject',
                            fieldLabel: _('activitypub.moderation.remote'),
                            allowBlank: false,
                            maxLength: 2048,
                            anchor: '100%'
                        },
                        {
                            xtype: 'textfield',
                            id: 'activitypub-moderation-target',
                            fieldLabel: _('activitypub.moderation.target'),
                            maxLength: 2048,
                            anchor: '100%'
                        },
                        {
                            xtype: 'textarea',
                            id: 'activitypub-moderation-reason',
                            fieldLabel: _('activitypub.moderation.reason'),
                            allowBlank: false,
                            maxLength: 4000,
                            height: 100,
                            anchor: '100%'
                        },
                        {
                            xtype: 'button',
                            text: _('activitypub.moderation.submit'),
                            handler: this.submitReport,
                            scope: this,
                            style: {
                                marginTop: '10px'
                            }
                        }
                    ]
                }
            ]
        }
    ];
    if (activitypub.config.canModerateInbound) {
        tabs.push({
            id: 'activitypub-moderation-tab-tools',
            title: _('activitypub.moderation.review_tools'),
            items: activitypub.account.moderatorTools()
        });
    }
    Ext.apply(config, {
        border: false,
        layout: 'form',
        items: [
            {
                xtype: 'modx-vtabs',
                id: 'activitypub-moderation-vtabs',
                items: tabs
            }
        ]
    });
    activitypub.panel.AccountModeration.superclass.constructor.call(this, config);
};

Ext.extend(activitypub.panel.AccountModeration, MODx.Panel, {
    setMute: function (muted) {
        var remote = Ext.getCmp('activitypub-moderation-remote');
        if (!remote.isValid()) {
            return;
        }
        this.send({
            action: muted
                ? 'MatDave\\ActivityPub\\Processors\\Moderation\\Mute'
                : 'MatDave\\ActivityPub\\Processors\\Moderation\\Unmute',
            remote: String(remote.getValue()).replace(/^\s+|\s+$/g, '')
        }, muted ? 'activitypub.moderation.muted' : 'activitypub.moderation.unmuted');
    },

    submitReport: function () {
        var subject = Ext.getCmp('activitypub-moderation-report-subject');
        var target = Ext.getCmp('activitypub-moderation-target');
        var reason = Ext.getCmp('activitypub-moderation-reason');
        if (!subject.isValid() || !target.isValid() || !reason.isValid()) {
            return;
        }
        this.send({
            action: 'MatDave\\ActivityPub\\Processors\\Moderation\\SubmitReport',
            subject: String(subject.getValue()).replace(/^\s+|\s+$/g, ''),
            target: String(target.getValue() || '').replace(/^\s+|\s+$/g, ''),
            reason: String(reason.getValue())
        }, 'activitypub.moderation.submitted', function () {
            reason.reset();
            target.reset();
        });
    },

    send: function (params, successKey, callback) {
        MODx.Ajax.request({
            url: activitypub.config.connectorUrl,
            params: params,
            listeners: {
                success: {
                    fn: function () {
                        if (callback) {
                            callback();
                        }
                        MODx.msg.status({
                            title: _('activitypub.moderation.account_tab'),
                            message: _(successKey),
                            delay: 3
                        });
                    }
                },
                failure: {
                    fn: function (response) {
                        MODx.msg.alert(
                            _('activitypub.moderation.account_tab'),
                            Ext.util.Format.htmlEncode((response || {}).message || _('activitypub.moderation.error'))
                        );
                    }
                }
            }
        });
    }
});
Ext.reg('activitypub-account-moderation', activitypub.panel.AccountModeration);
