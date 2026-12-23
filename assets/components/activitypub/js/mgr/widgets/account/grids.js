// The three grids of the My ActivityPub page. They call the same processors
// as the admin page; the server scopes an account-only caller to their own
// actor, so baseParams here are a convenience, never the security boundary.
activitypub.combo.AccountFollowerApproved = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        name: 'activitypub_account_follower_approved_filter',
        hiddenName: 'activitypub_account_follower_approved_filter',
        displayField: 'label',
        valueField: 'value',
        store: new Ext.data.SimpleStore({
            fields: ['label', 'value'],
            data: [
                [_('activitypub.account.all_followers'), ''],
                [_('activitypub.follower.filter_approved_yes'), '1'],
                [_('activitypub.account.filter_pending'), '0']
            ]
        }),
        mode: 'local',
        triggerAction: 'all',
        editable: false,
        selectOnFocus: false,
        preventRender: true,
        forceSelection: true,
        emptyText: _('activitypub.follower.filter_approved'),
        width: 140
    });
    activitypub.combo.AccountFollowerApproved.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.combo.AccountFollowerApproved, MODx.combo.ComboBox);
Ext.reg('activitypub-combo-account-follower-approved', activitypub.combo.AccountFollowerApproved);

activitypub.combo.AccountInteractionType = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        name: 'activitypub_account_interaction_type',
        hiddenName: 'activitypub_account_interaction_type',
        displayField: 'label',
        valueField: 'value',
        store: new Ext.data.SimpleStore({
            fields: ['label', 'value'],
            data: [
                [_('activitypub.filter.all'), ''],
                [_('activitypub.resource.type_reply'), 'Create'],
                [_('activitypub.resource.type_like'), 'Like'],
                [_('activitypub.resource.type_share'), 'Announce']
            ]
        }),
        mode: 'local',
        triggerAction: 'all',
        editable: false,
        selectOnFocus: false,
        preventRender: true,
        forceSelection: true,
        emptyText: _('activitypub.field.type'),
        width: 130
    });
    activitypub.combo.AccountInteractionType.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.combo.AccountInteractionType, MODx.combo.ComboBox);
Ext.reg('activitypub-combo-account-interaction-type', activitypub.combo.AccountInteractionType);

activitypub.grid.AccountActivity = function (config) {
    config = config || {};
    var actor = (activitypub.config.account || {}).actor || null;

    Ext.applyIf(config, {
        url: activitypub.config.connectorUrl,
        id: 'activitypub-account-activity-grid',
        baseParams: {
            action: 'MatDave\\ActivityPub\\Processors\\Activity\\GetList',
            actor: actor ? actor.id : -1,
            sort: 'createdon',
            dir: 'desc'
        },
        fields: [
            'id',
            'action',
            'type',
            'resource',
            'createdon',
            'actor_username',
            'resource_pagetitle',
            'status_excerpt',
            'status_audience'
        ],
        autoHeight: true,
        paging: true,
        remoteSort: true,
        sortBy: 'createdon',
        sortDir: 'DESC',
        grouping: true,
        groupBy: 'resource',
        groupingConfig: {
            groupRenderer: function(v, u, r) {
                return v ? r.data.resource_pagetitle + ' (' + v + ')' : 'Posts';
            },
            groupTextTpl: '{[values.rs[0].data.resource_pagetitle ? values.rs[0].data.resource_pagetitle + " (" + values.rs[0].data.id + ")"  : "Posts"]}: {[values.rs.length]} {[values.rs.length > 1 ? "Items" : "Item"]}',
        },
        autoExpandColumn: 'resource_pagetitle',
        emptyText: _('activitypub.account.empty_activity'),
        columns: [
            {
                header: _('id'),
                dataIndex: 'id',
                hidden: true
            },
            {
                header: _('resource'),
                dataIndex: 'resource',
                hidden: true
            },
            {
                header: _('activitypub.field.type'),
                dataIndex: 'action',
                width: 120
            },
            {
                header: _('activitypub.field.createdon'),
                dataIndex: 'createdon',
                width: 150,
                sortable: true
            },
            {
                header: _('activitypub.field.summary'),
                dataIndex: 'resource_pagetitle',
                renderer: function (value, metaData, record) {
                    if (value) {
                        return Ext.util.Format.htmlEncode(value);
                    }
                    var excerpt = record.get('status_excerpt');
                    if (!excerpt) {
                        return '';
                    }
                    var audience = record.get('status_audience');
                    var hint = _('activitypub.status.title');
                    if (audience) {
                        hint += ' / ' + _('activitypub.status.audience_' + audience);
                    }
                    return '<span title="' + Ext.util.Format.htmlEncode(hint) + '">' +
                        Ext.util.Format.htmlEncode(excerpt) + '</span>';
                }
            }
        ]
    });

    activitypub.grid.AccountActivity.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.grid.AccountActivity, MODx.grid.Grid, {
    getMenu: function () {
        return [
            {
                text: _('activitypub.account.view_payload'),
                handler: this.viewPayload
            }
        ];
    },

    viewPayload: function () {
        var win = MODx.load({
            xtype: 'activitypub-window-payload',
            title: _('activitypub.activity.payload_title'),
            note: _('activitypub.activity.payload_note'),
            action: 'MatDave\\ActivityPub\\Processors\\Activity\\GetPayload',
            record: this.menu.record,
            metaFields: [
                { name: 'action', lexicon: 'activitypub.field.type' },
                { name: 'resource_pagetitle', lexicon: 'activitypub.field.pagetitle' },
                { name: 'createdon', lexicon: 'activitypub.field.createdon' }
            ]
        });
        win.show();
        return true;
    }
});
Ext.reg('activitypub-account-activity-grid', activitypub.grid.AccountActivity);

activitypub.grid.AccountInteractions = function (config) {
    config = config || {};
    var actor = (activitypub.config.account || {}).actor || null;

    Ext.applyIf(config, {
        url: activitypub.config.connectorUrl,
        id: 'activitypub-account-interactions-grid',
        baseParams: {
            action: 'MatDave\\ActivityPub\\Processors\\Inbound\\GetList',
            owner: actor ? actor.id : -1
        },
        fields: [
            'id',
            'actor',
            'type',
            'remoteid',
            'target',
            'resource',
            'resource_pagetitle',
            'createdon'
        ],
        autoHeight: true,
        paging: true,
        remoteSort: false,
        sortBy: 'createdon',
        sortDir: 'DESC',
        autoExpandColumn: 'target',
        emptyText: _('activitypub.account.empty_interactions'),
        columns: [
            {
                header: _('id'),
                dataIndex: 'id',
                hidden: true
            },
            {
                header: _('activitypub.field.createdon'),
                dataIndex: 'createdon',
                width: 150
            },
            {
                header: _('activitypub.field.type'),
                dataIndex: 'type',
                width: 100,
                renderer: function (value) {
                    var labels = {
                        Create: 'activitypub.resource.type_reply',
                        Like: 'activitypub.resource.type_like',
                        Announce: 'activitypub.resource.type_share'
                    };
                    return labels[value] ? Ext.util.Format.htmlEncode(_(labels[value])) : Ext.util.Format.htmlEncode(value);
                }
            },
            {
                header: _('activitypub.field.actor'),
                dataIndex: 'actor',
                renderer: Ext.util.Format.htmlEncode
            },
            {
                header: _('activitypub.field.target'),
                dataIndex: 'target',
                renderer: Ext.util.Format.htmlEncode
            },
            {
                header: _('activitypub.field.pagetitle'),
                dataIndex: 'resource_pagetitle',
                width: 160
            }
        ],
        tbar: [
            {
                xtype: 'activitypub-combo-account-interaction-type',
                itemId: 'activitypub-account-interactions-type-filter',
                listeners: {
                    select: this.filterType,
                    scope: this
                }
            }
        ]
    });

    activitypub.grid.AccountInteractions.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.grid.AccountInteractions, MODx.grid.Grid, {
    filterType: function (combo) {
        this.getStore().baseParams.type = combo.getValue() || '';
        this.getBottomToolbar().changePage(1);
    },

    // The notification box's like/reply/share links land on this tab with the
    // matching type filter applied.
    setTypeFilter: function (type) {
        var map = { like: 'Like', reply: 'Create', share: 'Announce' };
        this.getStore().baseParams.type = map[type] || '';
        this.getBottomToolbar().changePage(1);
    },

    getMenu: function () {
        return [
            {
                text: _('activitypub.account.view_payload'),
                handler: this.viewPayload
            },
            {
                text: _('activitypub.moderation.manage_actor'),
                handler: this.moderateActor
            }
        ];
    },

    moderateActor: function () {
        activitypub.account.openModeration(this.menu.record.actor, this.menu.record.remoteid);
    },

    viewPayload: function () {
        var win = MODx.load({
            xtype: 'activitypub-window-payload',
            title: _('activitypub.inbound.payload_title'),
            note: _('activitypub.inbound.payload_note'),
            action: 'MatDave\\ActivityPub\\Processors\\Inbound\\GetPayload',
            record: this.menu.record,
            metaFields: [
                { name: 'actor', lexicon: 'activitypub.field.actor' },
                { name: 'type', lexicon: 'activitypub.field.type' },
                { name: 'createdon', lexicon: 'activitypub.field.createdon' }
            ]
        });
        win.show();
        return true;
    }
});
Ext.reg('activitypub-account-interactions-grid', activitypub.grid.AccountInteractions);

activitypub.grid.AccountFollowers = function (config) {
    config = config || {};
    var actor = (activitypub.config.account || {}).actor || null;

    Ext.applyIf(config, {
        url: activitypub.config.connectorUrl,
        id: 'activitypub-account-followers-grid',
        baseParams: {
            action: 'MatDave\\ActivityPub\\Processors\\Follower\\GetList',
            actor: actor ? actor.id : -1
        },
        fields: [
            'id',
            'actor',
            'user',
            'approved',
            'createdon'
        ],
        autoHeight: true,
        paging: true,
        remoteSort: false,
        sortBy: 'createdon',
        sortDir: 'DESC',
        autoExpandColumn: 'user',
        emptyText: _('activitypub.account.empty_followers'),
        columns: [
            {
                header: _('id'),
                dataIndex: 'id',
                hidden: true
            },
            {
                header: _('activitypub.field.follower'),
                dataIndex: 'user',
                renderer: Ext.util.Format.htmlEncode
            },
            {
                header: _('activitypub.field.approved'),
                dataIndex: 'approved',
                width: 110,
                renderer: {
                    fn: function (value, metaData) {
                        return this.rendYesNo(value, metaData);
                    },
                    scope: this
                }
            },
            {
                header: _('activitypub.field.createdon'),
                dataIndex: 'createdon',
                width: 150
            }
        ],
        tbar: this.getTbar(config)
    });

    activitypub.grid.AccountFollowers.superclass.constructor.call(this, config);

    this.on('afterRemoveRow', function () {
        activitypub.account.refresh();
    });
};
Ext.extend(activitypub.grid.AccountFollowers, MODx.grid.Grid, {
    getTbar: function (config) {
        var items = [];
        if (!(config || {}).readOnly) {
            items.push({
                text: _('selected_remove'),
                itemId: 'activitypub-account-followers-remove-multiple',
                handler: this.removeFollowers,
                disabled: true
            });
        }
        items.push('->', {
            xtype: 'activitypub-combo-account-follower-approved',
            itemId: 'activitypub-account-followers-approved-filter',
            listeners: {
                select: this.filterApproved,
                scope: this
            }
        }, {
            xtype: 'textfield',
            itemId: 'activitypub-account-followers-search',
            emptyText: _('search'),
            listeners: {
                change: {
                    fn: this.search,
                    scope: this,
                    buffer: 500
                }
            }
        });
        return items;
    },

    filterApproved: function (combo) {
        this.getStore().baseParams.approved = combo.getValue() || '';
        this.getBottomToolbar().changePage(1);
    },

    search: function (field, value) {
        this.getStore().baseParams.query = value;
        this.getBottomToolbar().changePage(1);
    },

    isApproved: function (value) {
        return value === true || value === 1 || value === '1';
    },

    getMenu: function () {
        if (this.config.readOnly) {
            return [{ text: _('activitypub.account.deleted'), disabled: true }];
        }
        var approved = this.isApproved(this.menu.record.approved);
        return [
            {
                text: approved ? _('activitypub.follower.unapprove') : _('activitypub.follower.approve'),
                handler: this.toggleFollowerApproval
            },
            {
                text: _('activitypub.moderation.manage_actor'),
                handler: this.moderateActor
            },
            '-',
            {
                text: _('remove'),
                handler: this.removeFollower
            },
            {
                text: _('selected_remove'),
                handler: this.removeFollowers
            }
        ];
    },

    moderateActor: function () {
        activitypub.account.openModeration(this.menu.record.user, '');
    },

    toggleFollowerApproval: function () {
        if (this.config.readOnly) {
            return;
        }
        var record = this.menu.record;
        var approved = this.isApproved(record.approved) ? 0 : 1;

        MODx.Ajax.request({
            url: activitypub.config.connectorUrl,
            params: {
                action: 'MatDave\\ActivityPub\\Processors\\Follower\\UpdateFromGrid',
                data: Ext.util.JSON.encode({
                    id: record.id,
                    approved: approved
                })
            },
            listeners: {
                success: {
                    fn: function () {
                        record.approved = approved;
                        var row = this.getStore().getById(record.id);
                        if (row) {
                            row.set('approved', approved);
                        }
                        this.getView().refresh();
                        activitypub.account.refresh();
                    },
                    scope: this
                }
            }
        });
    },

    removeFollower: function () {
        if (this.config.readOnly) {
            return;
        }
        this.getSelectionModel().selectRow(this.menu.recordIndex, false);
        this.menu.record.name = Ext.util.Format.htmlEncode(this.menu.record.user || this.menu.record.id);
        this.remove(
            'activitypub.follower_remove_confirm',
            'MatDave\\ActivityPub\\Processors\\Follower\\Remove'
        );
    },

    removeFollowers: function () {
        if (this.config.readOnly) {
            return false;
        }
        var followers = this.getSelectedAsList();
        if (!followers) {
            return false;
        }

        MODx.msg.confirm({
            title: _('selected_remove'),
            text: _('activitypub.follower_remove_multiple_confirm'),
            url: this.config.url,
            params: {
                action: 'MatDave\\ActivityPub\\Processors\\Follower\\RemoveMultiple',
                followers: followers
            },
            listeners: {
                success: {
                    fn: function () {
                        this.getSelectionModel().clearSelections();
                        this.refresh();
                        activitypub.account.refresh();
                    },
                    scope: this
                }
            }
        });

        return true;
    }
});
Ext.reg('activitypub-account-followers-grid', activitypub.grid.AccountFollowers);
