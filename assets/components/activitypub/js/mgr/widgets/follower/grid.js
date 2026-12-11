// Approved filter combo for the follower grid
activitypub.combo.FollowerApproved = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        name: 'activitypub_approved_filter',
        hiddenName: 'activitypub_approved_filter',
        displayField: 'label',
        valueField: 'value',
        store: new Ext.data.SimpleStore({
            fields: ['label', 'value'],
            data: [
                [_('activitypub.follower.filter_approved_all'), ''],
                [_('activitypub.follower.filter_approved_yes'), '1'],
                [_('activitypub.follower.filter_approved_no'), '0']
            ]
        }),
        mode: 'local',
        triggerAction: 'all',
        editable: false,
        selectOnFocus: false,
        preventRender: true,
        forceSelection: true,
        emptyText: _('activitypub.follower.filter_approved'),
        width: 120
    });
    activitypub.combo.FollowerApproved.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.combo.FollowerApproved, MODx.combo.ComboBox);
Ext.reg('activitypub-combo-follower-approved', activitypub.combo.FollowerApproved);

activitypub.grid.Follower = function (config) {
    config = config || {};
    this.sm = new Ext.grid.CheckboxSelectionModel();

    Ext.applyIf(config, {
        url: activitypub.config.connectorUrl,
        baseParams: {
            action: 'MatDave\\ActivityPub\\Processors\\Follower\\GetList'
        },
        fields: [
            'id',
            'actor',
            'user',
            'approved',
            'createdon'
        ],
        autosave: true,
        autosaveErrorMsg: _('activitypub.follower_err_save'),
        save_action: 'MatDave\\ActivityPub\\Processors\\Follower\\UpdateFromGrid',
        autoHeight: true,
        paging: true,
        remoteSort: false,
        autoExpandColumn: 'user',
        sm: this.sm,
        columns: [
            this.sm,
            {
                header: _('id'),
                dataIndex: 'id',
                sortable: true,
                hidden: true
            },
            {
                header: _('activitypub.field.actor'),
                dataIndex: 'actor',
                width: 140,
                renderer: function (value) {
                    var combo = this.getActorCombo();
                    if (combo && combo.store) {
                        var actor = combo.store.getById(value);
                        if (actor) {
                            return Ext.util.Format.htmlEncode(actor.get('username'));
                        }
                    }
                    return value;
                },
                scope: this
            },
            {
                header: _('activitypub.field.follower'),
                dataIndex: 'user',
                sortable: false
            },
            {
                header: _('activitypub.field.approved'),
                dataIndex: 'approved',
                width: 100,
                editor: {
                    xtype: 'combo-boolean'
                },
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
                width: 140
            }
        ],
        tbar: this.getTbar(config)
    });

    activitypub.grid.Follower.superclass.constructor.call(this, config);

    this.getSelectionModel().on('selectionchange', this.updateBulkButton, this);

    this.on('render', function () {
        var combo = this.getActorCombo();
        if (!combo) {
            return;
        }
        combo.store.on('load', function () {
            this.getView().refresh();
        }, this);
        if (combo.store.getTotalCount() === 0) {
            combo.store.load({
                params: {
                    start: 0,
                    limit: 0
                }
            });
        }
    }, this);
};

Ext.extend(activitypub.grid.Follower, MODx.grid.Grid, {
    getTbar: function () {
        return [
            {
                text: _('selected_remove'),
                itemId: 'activitypub-follower-remove-multiple',
                handler: this.removeFollowers,
                disabled: true
            },
            '->',
            {
                xtype: 'activitypub-combo-actor',
                itemId: 'activitypub-follower-actor-filter',
                emptyText: _('activitypub.field.actor'),
                listeners: {
                    select: this.filterActor,
                    scope: this
                }
            },
            {
                xtype: 'activitypub-combo-follower-approved',
                itemId: 'activitypub-follower-approved-filter',
                emptyText: _('activitypub.follower.filter_approved'),
                listeners: {
                    select: this.filterApproved,
                    scope: this
                }
            },
            {
                xtype: 'textfield',
                itemId: 'activitypub-follower-search',
                emptyText: _('search'),
                listeners: {
                    change: {
                        fn: this.search,
                        scope: this,
                        buffer: 500
                    },
                    render: {
                        fn: function (cmp) {
                            new Ext.KeyMap(cmp.getEl(), {
                                key: Ext.EventObject.ENTER,
                                fn: function () {
                                    this.blur();
                                    return true;
                                },
                                scope: cmp
                            });
                        },
                        scope: this
                    }
                }
            }
        ];
    },

    getActorCombo: function () {
        var toolbar = this.getTopToolbar();
        return toolbar ? toolbar.getComponent('activitypub-follower-actor-filter') : null;
    },

    filterActor: function (combo) {
        this.getStore().baseParams.actor = combo.getValue() || '';
        this.getBottomToolbar().changePage(1);
    },

    filterApproved: function (combo) {
        this.getStore().baseParams.approved = combo.getValue() || '';
        this.getBottomToolbar().changePage(1);
    },

    search: function (field, value) {
        this.getStore().baseParams.query = value;
        this.getBottomToolbar().changePage(1);
    },

    updateBulkButton: function () {
        var button = this.getTopToolbar().getComponent('activitypub-follower-remove-multiple');
        if (button) {
            button.setDisabled(this.getSelectionModel().getSelections().length === 0);
        }
    },

    getMenu: function () {
        var approved = this.isApproved(this.menu.record.approved);
        return [
            {
                text: approved ? _('activitypub.follower.unapprove') : _('activitypub.follower.approve'),
                handler: this.toggleFollowerApproval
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

    isApproved: function (value) {
        return value === true || value === 1 || value === '1';
    },

    toggleFollowerApproval: function () {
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
                    },
                    scope: this
                }
            }
        });
    },

    removeFollower: function () {
        this.getSelectionModel().selectRow(this.menu.recordIndex, false);
        this.menu.record.name = Ext.util.Format.htmlEncode(this.menu.record.user || this.menu.record.id);
        this.remove(
            'activitypub.follower_remove_confirm',
            'MatDave\\ActivityPub\\Processors\\Follower\\Remove'
        );
    },

    removeFollowers: function () {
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
                    },
                    scope: this
                }
            }
        });

        return true;
    }
});

Ext.reg('activitypub-grid-follower', activitypub.grid.Follower);
