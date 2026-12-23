// The outbound Like/Boost list. On the ActivityPub manager page it lists
// every actor's interactions; with `own: true` (the My ActivityPub page)
// every request carries own=1, which the server pins to the caller's own
// actor, and the actor picker and column are left out. `canPublish: false`
// leaves out Like, Boost, Undo and Remove.
activitypub.grid.Remote = function (config) {
    config = config || {};
    this.own = config.own === true;
    this.canPublish = config.canPublish !== false;
    this.sm = new Ext.grid.CheckboxSelectionModel();

    var baseParams = {
        action: 'MatDave\\ActivityPub\\Processors\\Outbound\\GetList'
    };
    if (this.own) {
        baseParams.own = 1;
    }

    Ext.applyIf(config, {
        url: activitypub.config.connectorUrl,
        baseParams: baseParams,
        fields: [
            'id',
            'type',
            'object',
            'remoteactor',
            'actorname',
            'createdon'
        ],
        autoHeight: true,
        paging: true,
        remoteSort: false,
        autoExpandColumn: 'object',
        sm: this.canPublish ? this.sm : new Ext.grid.RowSelectionModel({ singleSelect: true }),
        columns: [
            this.canPublish ? this.sm : null,
            {
                header: _('id'),
                dataIndex: 'id',
                sortable: true,
                hidden: true
            },
            {
                header: _('activitypub.field.createdon'),
                dataIndex: 'createdon',
                width: 140
            },
            {
                header: _('activitypub.field.type'),
                dataIndex: 'type',
                width: 90
            },
            {
                header: _('activitypub.field.actor'),
                dataIndex: 'actorname',
                width: 120,
                hidden: this.own
            },
            {
                header: _('activitypub.field.object'),
                dataIndex: 'object'
            },
            {
                header: _('activitypub.field.remoteactor'),
                dataIndex: 'remoteactor',
                width: 200
            }
        ].filter(Boolean),
        tbar: this.canPublish ? this.getTbar(config) : null
    });

    activitypub.grid.Remote.superclass.constructor.call(this, config);

    if (this.canPublish) {
        this.getSelectionModel().on('selectionchange', this.updateBulkButton, this);
    }
};

Ext.extend(activitypub.grid.Remote, MODx.grid.Grid, {
    getTbar: function () {
        var actorField = this.own
            ? null
            : {
                xtype: 'activitypub-combo-actor',
                itemId: 'activitypub-remote-actor',
                emptyText: _('activitypub.field.actor'),
                width: 180,
                // the site actor is the default author of outbound Likes/Boosts
                value: (activitypub.config.siteActor || {}).id || ''
            };
        return [
            {
                xtype: 'textfield',
                itemId: 'activitypub-remote-object',
                emptyText: _('activitypub.remote.object_url'),
                flex: 1,
                listeners: {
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
            },
            actorField,
            {
                text: _('activitypub.remote.like'),
                itemId: 'activitypub-remote-like',
                handler: this.sendLike,
                scope: this
            },
            {
                text: _('activitypub.remote.boost'),
                itemId: 'activitypub-remote-boost',
                handler: this.sendBoost,
                scope: this
            },
            '->',
            {
                text: _('selected_remove'),
                itemId: 'activitypub-remote-remove-multiple',
                handler: this.removeOutbounds,
                disabled: true
            }
        ].filter(Boolean);
    },

    /** The request parameters, with own=1 on the My ActivityPub page. */
    params: function (params) {
        if (this.own) {
            params.own = 1;
        }
        return params;
    },

    updateBulkButton: function () {
        var button = this.getTopToolbar().getComponent('activitypub-remote-remove-multiple');
        if (button) {
            button.setDisabled(this.getSelectionModel().getSelections().length === 0);
        }
    },

    sendLike: function () {
        this.send(
            'MatDave\\ActivityPub\\Processors\\Outbound\\Like',
            _('activitypub.remote.like_confirm')
        );
    },

    sendBoost: function () {
        this.send(
            'MatDave\\ActivityPub\\Processors\\Outbound\\Announce',
            _('activitypub.remote.boost_confirm')
        );
    },

    send: function (action, confirmText) {
        var toolbar = this.getTopToolbar();
        // in own mode the server uses the caller's own actor
        var actor = this.own ? 'own' : toolbar.getComponent('activitypub-remote-actor').getValue();
        var object = Ext.util.Format.trim(toolbar.getComponent('activitypub-remote-object').getValue());
        if (!actor || !object) {
            MODx.msg.alert(_('activitypub.manage.remote'), _('activitypub.remote_err_input'));
            return;
        }
        MODx.msg.confirm({
            title: _('activitypub.manage.remote'),
            text: confirmText,
            url: this.config.url,
            params: this.params({
                action: action,
                actor: this.own ? '' : actor,
                object: object
            }),
            listeners: {
                success: {
                    fn: function () {
                        toolbar.getComponent('activitypub-remote-object').setValue('');
                        this.getBottomToolbar().changePage(1);
                        this.refresh();
                    },
                    scope: this
                }
            }
        });
    },

    getMenu: function () {
        var menu = [
            {
                text: _('activitypub.remote.view_payload'),
                handler: this.viewPayload
            }
        ];
        if (!this.canPublish) {
            return menu;
        }
        return menu.concat([
            '-',
            {
                text: _('activitypub.remote.undo'),
                handler: this.undoOutbound
            },
            '-',
            {
                text: _('remove'),
                handler: this.removeOutbound
            },
            {
                text: _('selected_remove'),
                handler: this.removeOutbounds
            }
        ]);
    },

    viewPayload: function () {
        var win = MODx.load({
            xtype: 'activitypub-window-payload',
            title: _('activitypub.remote.payload_title'),
            note: _('activitypub.remote.payload_note'),
            action: 'MatDave\\ActivityPub\\Processors\\Outbound\\GetPayload',
            params: this.own ? { own: 1 } : null,
            record: this.menu.record,
            metaFields: [
                {name: 'type', lexicon: 'activitypub.field.type'},
                {name: 'object', lexicon: 'activitypub.field.object'},
                {name: 'remoteactor', lexicon: 'activitypub.field.remoteactor'},
                {name: 'createdon', lexicon: 'activitypub.field.createdon'}
            ]
        });
        win.show();
        return true;
    },

    undoOutbound: function () {
        this.getSelectionModel().selectRow(this.menu.recordIndex, false);
        var record = this.menu.record;
        var name = [
            Ext.util.Format.htmlEncode(record.type),
            Ext.util.Format.htmlEncode(record.object)
        ].filter(Boolean).join(' - ') || record.id;
        MODx.msg.confirm({
            title: _('activitypub.remote.undo'),
            text: _('activitypub.remote_undo_confirm').replace('[[+name]]', name),
            url: this.config.url,
            params: this.params({
                action: 'MatDave\\ActivityPub\\Processors\\Outbound\\Undo',
                id: record.id
            }),
            listeners: {
                success: {
                    fn: function () {
                        this.refresh();
                    },
                    scope: this
                }
            }
        });
    },

    removeOutbound: function () {
        this.getSelectionModel().selectRow(this.menu.recordIndex, false);
        this.menu.record.name = [
            Ext.util.Format.htmlEncode(this.menu.record.type),
            Ext.util.Format.htmlEncode(this.menu.record.object)
        ].filter(Boolean).join(' - ') || this.menu.record.id;
        // not this.remove(): it cannot carry own=1
        MODx.msg.confirm({
            title: _('remove'),
            text: _('activitypub.remote_remove_confirm', this.menu.record),
            url: this.config.url,
            params: this.params({
                action: 'MatDave\\ActivityPub\\Processors\\Outbound\\Remove',
                id: this.menu.record.id
            }),
            listeners: {
                success: {
                    fn: function () {
                        this.refresh();
                    },
                    scope: this
                }
            }
        });
    },

    removeOutbounds: function () {
        var outbounds = this.getSelectedAsList();
        if (!outbounds) {
            return false;
        }

        MODx.msg.confirm({
            title: _('selected_remove'),
            text: _('activitypub.remote_remove_multiple_confirm'),
            url: this.config.url,
            params: this.params({
                action: 'MatDave\\ActivityPub\\Processors\\Outbound\\RemoveMultiple',
                outbounds: outbounds
            }),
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

Ext.reg('activitypub-grid-remote', activitypub.grid.Remote);
