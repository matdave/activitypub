// The review box of the My ActivityPub page: the new-activity counts of the
// caller's own actor, the per-type notification toggles, and the "mark all
// read" action. One summary request on render, like the delivery-queue
// banner: no polling. Counts are display-only; disabling a type hides its
// count without touching the stored inbound rows.
activitypub.panel.AccountReviewCounts = function (config) {
    config = config || {};
    Ext.apply(config, {
        border: false,
        hidden: true,
        html: ''
    });
    activitypub.panel.AccountReviewCounts.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.panel.AccountReviewCounts, MODx.Panel, {
    renderCounts: function (summary) {
        var types = ['like', 'reply', 'share', 'follow'];
        var total = 0;
        var links = [];
        for (var i = 0; i < types.length; i++) {
            var type = types[i];
            var count = Math.max(0, parseInt((summary.counts || {})[type], 10) || 0);
            if (!(summary.enabled || {})[type]) {
                continue;
            }
            total += count;
            links.push(
                '<a href="javascript:;" style="margin-right: 18px; text-decoration: none;" ' +
                    'onclick="activitypub.account.show(\'' + type + '\'); return false;">' +
                    '<strong style="font-size: 18px;">' + count + '</strong> ' +
                    Ext.util.Format.htmlEncode(_('activitypub.account.' + type)) +
                '</a>'
            );
        }
        if (total === 0) {
            this.update('');
            this.hide();
            return;
        }
        var mark = '<a href="javascript:;" onclick="activitypub.account.markAllRead(); return false;">' +
            Ext.util.Format.htmlEncode(_('activitypub.account.mark_all_read')) + '</a>';
        this.update(
            '<div style="padding: 10px 12px; border: 1px solid #b6d4e8; background: #eef7fc;">' +
                '<div style="font-weight: bold; margin-bottom: 6px;">' +
                    Ext.util.Format.htmlEncode(_('activitypub.account.new_activity')) +
                '</div>' +
                '<div>' + links.join('') + '</div>' +
                '<div style="margin-top: 6px;">' + mark + '</div>' +
            '</div>'
        );
        this.show();
    }
});
Ext.reg('activitypub-account-review-counts', activitypub.panel.AccountReviewCounts);

activitypub.panel.AccountToggles = function (config) {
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
    activitypub.panel.AccountToggles.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.panel.AccountToggles, MODx.Panel, {
    getToggle: function (type, checked) {
        return {
            xtype: 'checkbox',
            id: 'activitypub-account-toggle-' + type,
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
            var field = Ext.getCmp('activitypub-account-toggle-' + type);
            types[type] = field ? field.getValue() === true : true;
        });
        return types;
    },

    applyPrefs: function (prefs) {
        var types = (prefs || {}).types || {};
        Ext.each(['like', 'reply', 'share', 'follow'], function (type) {
            var field = Ext.getCmp('activitypub-account-toggle-' + type);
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
Ext.reg('activitypub-account-toggles', activitypub.panel.AccountToggles);

activitypub.panel.AccountReview = function (config) {
    config = config || {};
    Ext.apply(config, {
        border: false,
        id: 'activitypub-account-review',
        cls: 'activitypub-account-review',
        items: [
            {
                xtype: 'form',
                border: false,
                layout: 'form',
                cls: 'main-wrapper',
                defaults: {anchor: '100%'},
                items: [
                    {
                        xtype: 'panel',
                        border: false,
                        html: '<p class="panel-desc">' +
                            Ext.util.Format.htmlEncode(_('activitypub.status.composer_desc')) +
                            '</p>'
                    },
                    {
                        xtype: 'activitypub-account-review-counts',
                        id: 'activitypub-account-review-counts'
                    },
                    {
                        xtype: 'activitypub-account-toggles',
                        id: 'activitypub-account-toggles',
                        prefs: (config.prefs || {})
                    }
                ]
            }
        ]
    });
    activitypub.panel.AccountReview.superclass.constructor.call(this, config);

    this.on('afterrender', this.loadSummary, this);
};
Ext.extend(activitypub.panel.AccountReview, MODx.Panel, {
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
                        var counts = Ext.getCmp('activitypub-account-review-counts');
                        if (counts) {
                            counts.renderCounts(this.summary);
                        }
                        var toggles = Ext.getCmp('activitypub-account-toggles');
                        if (toggles) {
                            toggles.applyPrefs(this.summary.prefs || {});
                        }
                        activitypub.account.updateActorState(this.summary.actor || null);
                    },
                    scope: this
                }
            }
        });
    }
});
Ext.reg('activitypub-account-review', activitypub.panel.AccountReview);
