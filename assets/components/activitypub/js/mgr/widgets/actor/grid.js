// Active/deleted filter combo for the actor grid
activitypub.combo.ActorShowDeleted = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        name: 'activitypub_showdeleted_filter',
        hiddenName: 'activitypub_showdeleted_filter',
        displayField: 'label',
        valueField: 'value',
        store: new Ext.data.SimpleStore({
            fields: ['label', 'value'],
            data: [
                [_('activitypub.actor.filter_showdeleted_active'), ''],
                [_('activitypub.actor.filter_showdeleted_all'), '1']
            ]
        }),
        mode: 'local',
        triggerAction: 'all',
        editable: false,
        selectOnFocus: false,
        preventRender: true,
        forceSelection: true,
        emptyText: _('activitypub.actor.filter_showdeleted'),
        width: 150
    });
    activitypub.combo.ActorShowDeleted.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.combo.ActorShowDeleted, MODx.combo.ComboBox);
Ext.reg('activitypub-combo-actor-showdeleted', activitypub.combo.ActorShowDeleted);

activitypub.grid.Actor = function (config) {
    config = config || {};
    this.sm = new Ext.grid.CheckboxSelectionModel();

    Ext.applyIf(config, {
        url: activitypub.config.connectorUrl,
        baseParams: {
            action: 'MatDave\\ActivityPub\\Processors\\Actor\\GetList',
            sort: 'username',
            dir: 'asc'
        },
        fields: [
            'id',
            'type',
            'user',
            'username',
            'fullname',
            'profile',
            'icon',
            'raw_icon',
            'manuallyApprovesFollowers',
            'deletedon'
        ],
        autosave: true,
        autosaveErrorMsg: _('activitypub.actor_err_save'),
        save_action: 'MatDave\\ActivityPub\\Processors\\Actor\\UpdateFromGrid',
        autoHeight: true,
        paging: true,
        remoteSort: true,
        sortBy: 'username',
        sortDir: 'ASC',
        autoExpandColumn: 'username',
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
                header: _('activitypub.field.type'),
                dataIndex: 'type',
                width: 110,
                sortable: true,
                editor: {
                    xtype: 'activitypub-combo-actor_type'
                }
            },
            {
                header: _('username'),
                dataIndex: 'username',
                width: 140,
                sortable: true,
                renderer: function (value, metaData, record) {
                    var label = Ext.util.Format.htmlEncode(value || '');
                    if (record.get('deletedon')) {
                        label += ' ' + Ext.util.Format.htmlEncode(_('activitypub.actor_pending_deletion'));
                    }
                    return label;
                }
            },
            {
                header: _('activitypub.field.fullname'),
                dataIndex: 'fullname',
                width: 160,
                sortable: true,
                editor: {
                    xtype: 'textfield',
                    maxLength: 100
                }
            },
            {
                header: _('activitypub.field.profile'),
                dataIndex: 'profile',
                width: 180,
                editor: {
                    xtype: 'textfield',
                    maxLength: 255
                }
            },
            {
                header: _('activitypub.field.icon'),
                dataIndex: 'icon',
                width: 180,
                editor: {
                    xtype: 'modx-combo-browser',
                    fieldLabel: _('activitypub.field.icon'),
                    name: 'icon',
                    anchor: '100%',
                    editable: true,
                    maxLength: 255,
                    source: MODx.config['photo_profile_source'] || MODx.config.default_media_source,
                    listeners: {
                        select: {
                            fn: function (data) {
                                this.setValue(data.fullRelativeUrl);
                            }
                        }
                    }
                },
                renderer: function (value, metaData, record) {
                    return record.get('raw_icon');
                }
            },
            {
                header: _('activitypub.field.manuallyApprovesFollowers'),
                dataIndex: 'manuallyApprovesFollowers',
                width: 180,
                editor: {
                    xtype: 'combo-boolean'
                },
                renderer: {
                    fn: function (value, metaData) {
                        return this.rendYesNo(value, metaData);
                    },
                    scope: this
                }
            }
        ],
        tbar: this.getTbar(config)
    });

    activitypub.grid.Actor.superclass.constructor.call(this, config);

    this.getSelectionModel().on('selectionchange', this.updateBulkButton, this);
};

Ext.extend(activitypub.grid.Actor, MODx.grid.Grid, {
    getTbar: function () {
        return [
            {
                text: _('activitypub.actor.create'),
                cls: 'primary-button',
                handler: this.createActor
            },
            {
                text: _('selected_remove'),
                itemId: 'activitypub-actor-remove-multiple',
                handler: this.removeActors,
                disabled: true
            },
            '->',
            {
                xtype: 'activitypub-combo-actor-showdeleted',
                itemId: 'activitypub-actor-showdeleted-filter',
                emptyText: _('activitypub.actor.filter_showdeleted'),
                listeners: {
                    select: this.filterShowDeleted,
                    scope: this
                }
            }
        ];
    },

    updateBulkButton: function () {
        var button = this.getTopToolbar().getComponent('activitypub-actor-remove-multiple');
        if (button) {
            button.setDisabled(this.getSelectionModel().getSelections().length === 0);
        }
    },

    filterShowDeleted: function (combo) {
        this.getStore().baseParams.showdeleted = combo.getValue() || '';
        this.getBottomToolbar().changePage(1);
    },

    getMenu: function () {
        var menu = [
            {
                text: _('activitypub.actor.update'),
                handler: this.editActor
            }
        ];
        // a pending-deletion actor publishes nothing, so it cannot be renamed
        if (!this.menu.record.deletedon) {
            menu.push({
                text: _('activitypub.actor.rename'),
                handler: this.renameActor
            });
        }
        menu.push(
            {
                text: _('activitypub.actor.remove'),
                handler: this.removeActor
            },
            {
                text: _('selected_remove'),
                handler: this.removeActors
            }
        );
        return menu;
    },

    createActor: function () {
        var win = MODx.load({
            xtype: 'activitypub-window-actor',
            isUpdate: false,
            listeners: {
                success: {
                    fn: function () {
                        this.refresh();
                    },
                    scope: this
                }
            }
        });
        win.show();
        return true;
    },

    editActor: function () {
        var record = this.menu.record;
        record.icon = record.raw_icon ?? '';
        var win = MODx.load({
            xtype: 'activitypub-window-actor',
            isUpdate: true,
            record: record,
            listeners: {
                success: {
                    fn: function () {
                        this.refresh();
                    },
                    scope: this
                }
            }
        });
        win.show();
        return true;
    },

    renameActor: function () {
        return activitypub.renameActor(this.menu.record, this, function () {
            this.refresh();
        });
    },

    removeActor: function () {
        this.getSelectionModel().selectRow(this.menu.recordIndex, false);
        this.menu.record.name = Ext.util.Format.htmlEncode(
            this.menu.record.username || this.menu.record.fullname || this.menu.record.id
        );
        this.remove(
            'activitypub.actor_remove_confirm',
            'MatDave\\ActivityPub\\Processors\\Actor\\Remove'
        );
    },

    removeActors: function () {
        var actors = this.getSelectedAsList();
        if (!actors) {
            return false;
        }

        MODx.msg.confirm({
            title: _('selected_remove'),
            text: _('activitypub.actor_remove_multiple_confirm'),
            url: this.config.url,
            params: {
                action: 'MatDave\\ActivityPub\\Processors\\Actor\\RemoveMultiple',
                actors: actors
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

Ext.reg('activitypub-grid-actor', activitypub.grid.Actor);
