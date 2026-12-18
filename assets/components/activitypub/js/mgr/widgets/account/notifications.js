// The notification box and preferences of the My ActivityPub page: the
// new-activity counts of the caller's own actor, the per-type toggles and the
// "mark all read" action. One summary request on render, like the
// delivery-queue banner: no polling. Counts are display-only; disabling a
// type hides its count without touching the stored inbound rows.
activitypub.panel.AccountNotificationCounts = function (config) {
    config = config || {};
    Ext.apply(config, {
        border: true,
        hidden: true,
        closable: true,
        html: '',
        cls: 'panel-desc ls-panel-desc',
        bbar: [
            {
                xtype: 'button',
                text: _('activitypub.account.mark_all_read'),
                handler: this.markAllRead,
                scope: this
            }
        ]
    });
    activitypub.panel.AccountNotificationCounts.superclass.constructor.call(this, config);

    this.on('afterrender', this.loadSummary, this);
};
Ext.extend(activitypub.panel.AccountNotificationCounts, MODx.Panel, {
    renderCounts: function (summary) {
        var types = ['like', 'reply', 'share', 'follow'];
        var total = 0;
        var links = [];
        for (var i = 0; i < types.length; i++) {
            var type = types[i];
            var count = Math.max(0, parseInt((summary.counts || {})[type], 10) || 0);
            if (!(summary.enabled || {})[type] || !count) {
                continue;
            }
            total += count;
            links.push(
                '<a href="javascript:;" style="margin-right: 18px; text-decoration: none;" ' +
                    'onclick="activitypub.account.show(\'' + type + '\'); return false;">' +
                    '<strong style="font-size: 18px;">' + count + '</strong> ' +
                    Ext.util.Format.htmlEncode(_('activitypub.account.count_' + type)) +
                '</a>'
            );
        }
        if (total === 0) {
            this.update('');
            this.hide();
            return;
        }
        this.update(
            '<div>' +
                '<div style="font-weight: bold; margin-bottom: 6px;">' +
                    Ext.util.Format.htmlEncode(_('activitypub.account.new_activity')) +
                '</div>' +
                '<div>' + links.join('') + '</div>' +
            '</div>'
        );
        this.show();
    },
    loadSummary: function () {
        MODx.Ajax.request({
            url: activitypub.config.connectorUrl,
            params: {
                action: 'MatDave\\ActivityPub\\Processors\\Account\\GetSummary'
            },
            listeners: {
                success: {
                    fn: function (response) {
                        this.summary = (response || {}).object || {};
                        this.renderCounts(this.summary);
                        activitypub.account.updateActorState(this.summary.actor || null);
                    },
                    scope: this
                }
            }
        });
    },
    markAllRead: function () {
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
                        this.hide();
                    },
                    scope: this
                }
            }
        });
    }
});
Ext.reg('activitypub-account-notification-counts', activitypub.panel.AccountNotificationCounts);

activitypub.panel.AccountNotificationToggles = function (config) {
    config = config || {};
    var prefs = config.prefs || {};
    var types = prefs.types || {};
    Ext.apply(config, {
        border: false,
        defaults: {
            border: false,
            hideLabel: true
        },
        style: {
            marginTop: '10px'
        },
        items: [
            this.getToggle('like', types.like),
            this.getToggle('reply', types.reply),
            this.getToggle('share', types.share),
            this.getToggle('follow', types.follow)
        ]
    });
    activitypub.panel.AccountNotificationToggles.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.panel.AccountNotificationToggles, MODx.Panel, {
    getToggle: function (type, checked) {
        return {
            xtype: 'checkbox',
            id: 'activitypub-account-notification-toggle-' + type,
            boxLabel: _('activitypub.account.toggle_' + type),
            checked: checked !== false,
            listeners: {
                change: {
                    fn: function () {
                        this.saveTypes();
                    },
                    scope: this
                }
            }
        };
    },

    getValues: function () {
        var types = {};
        Ext.each(['like', 'reply', 'share', 'follow'], function (type) {
            var field = Ext.getCmp('activitypub-account-notification-toggle-' + type);
            types[type] = field ? field.getValue() === true : true;
        });
        return types;
    },

    applyPrefs: function (prefs) {
        var types = (prefs || {}).types || {};
        Ext.each(['like', 'reply', 'share', 'follow'], function (type) {
            var field = Ext.getCmp('activitypub-account-notification-toggle-' + type);
            if (field) {
                field.setValue(types[type] !== false);
            }
        }, this);
    },

    saveTypes: function () {
        MODx.Ajax.request({
            url: activitypub.config.connectorUrl,
            params: {
                action: 'MatDave\\ActivityPub\\Processors\\Account\\SavePreferences',
                types: Ext.util.JSON.encode(this.getValues())
            },
            listeners: {
                success: {
                    fn: function (response) {
                        this.applyPrefs((response || {}).object || {});
                        activitypub.account.refresh();
                    },
                    scope: this
                },
                failure: {
                    fn: function () {
                        MODx.msg.alert(_('error'), _('activitypub.account.err_save'));
                    },
                    scope: this
                }
            }
        });
    }
});
Ext.reg('activitypub-account-notification-toggles', activitypub.panel.AccountNotificationToggles);

activitypub.panel.AccountNotifications = function (config) {
    config = config || {};
    Ext.apply(config, {
        border: false,
        id: 'activitypub-account-notifications',
        cls: 'activitypub-account-notifications',
        items: [
            {
                xtype: 'form',
                border: false,
                layout: 'form',
                defaults: {anchor: '100%'},
                items: [
                    {
                        xtype: 'activitypub-account-notification-toggles',
                        id: 'activitypub-account-notification-toggles',
                        prefs: (config.prefs || {})
                    }
                ]
            }
        ]
    });
    activitypub.panel.AccountNotifications.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.panel.AccountNotifications, MODx.Panel, {});
Ext.reg('activitypub-account-notifications', activitypub.panel.AccountNotifications);
