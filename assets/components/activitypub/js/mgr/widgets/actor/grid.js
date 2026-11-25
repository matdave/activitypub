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
            'manuallyApprovesFollowers'
        ],
        autosave: true,
        autosaveErrorMsg: _('activitypub.actor_err_save'),
        save_action: 'MatDave\\ActivityPub\\Processors\\Actor\\UpdateFromGrid',
        autoHeight: true,
        paging: true,
        remoteSort: true,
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
                sortable: true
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
                    xtype: 'textfield',
                    maxLength: 255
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
            }
        ];
    },

    updateBulkButton: function () {
        var button = this.getTopToolbar().getComponent('activitypub-actor-remove-multiple');
        if (button) {
            button.setDisabled(this.getSelectionModel().getSelections().length === 0);
        }
    },

    getMenu: function () {
        return [
            {
                text: _('activitypub.actor.update'),
                handler: this.editActor
            },
            {
                text: _('activitypub.actor.remove'),
                handler: this.removeActor
            },
            {
                text: _('selected_remove'),
                handler: this.removeActors
            }
        ];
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
        var win = MODx.load({
            xtype: 'activitypub-window-actor',
            isUpdate: true,
            record: this.menu.record,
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
