activitypub.grid.Inbound = function (config) {
    config = config || {};
    this.sm = new Ext.grid.CheckboxSelectionModel();

    Ext.applyIf(config, {
        url: activitypub.config.connectorUrl,
        baseParams: {
            action: 'MatDave\\ActivityPub\\Processors\\Inbound\\GetList'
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
        autoExpandColumn: 'actor',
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
                header: _('activitypub.field.createdon'),
                dataIndex: 'createdon',
                width: 140
            },
            {
                header: _('activitypub.field.type'),
                dataIndex: 'type',
                width: 100
            },
            {
                header: _('activitypub.field.actor'),
                dataIndex: 'actor'
            },
            {
                header: _('activitypub.field.target'),
                dataIndex: 'target'
            },
            {
                header: _('activitypub.field.pagetitle'),
                dataIndex: 'resource_pagetitle',
                width: 160
            }
        ],
        tbar: this.getTbar(config)
    });

    activitypub.grid.Inbound.superclass.constructor.call(this, config);

    this.getSelectionModel().on('selectionchange', this.updateBulkButton, this);
};

Ext.extend(activitypub.grid.Inbound, MODx.grid.Grid, {
    getTbar: function () {
        return [
            {
                text: _('selected_remove'),
                itemId: 'activitypub-inbound-remove-multiple',
                handler: this.removeInbounds,
                disabled: true
            },
            '->',
            {
                xtype: 'activitypub-combo-activity_type',
                itemId: 'activitypub-inbound-type-filter',
                emptyText: _('activitypub.field.type'),
                listeners: {
                    select: this.filterType,
                    scope: this
                }
            },
            {
                xtype: 'textfield',
                itemId: 'activitypub-inbound-search',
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

    filterType: function (combo) {
        this.getStore().baseParams.type = combo.getValue() || '';
        this.getBottomToolbar().changePage(1);
    },

    search: function (field, value) {
        this.getStore().baseParams.query = value;
        this.getBottomToolbar().changePage(1);
    },

    updateBulkButton: function () {
        var button = this.getTopToolbar().getComponent('activitypub-inbound-remove-multiple');
        if (button) {
            button.setDisabled(this.getSelectionModel().getSelections().length === 0);
        }
    },

    getMenu: function () {
        return [
            {
                text: _('activitypub.inbound.view_payload'),
                handler: this.viewPayload
            },
            '-',
            {
                text: _('remove'),
                handler: this.removeInbound
            },
            {
                text: _('selected_remove'),
                handler: this.removeInbounds
            }
        ];
    },

    viewPayload: function () {
        var win = MODx.load({
            xtype: 'activitypub-window-payload',
            title: _('activitypub.inbound.payload_title'),
            note: _('activitypub.inbound.payload_note'),
            action: 'MatDave\\ActivityPub\\Processors\\Inbound\\GetPayload',
            record: this.menu.record,
            metaFields: [
                {name: 'actor', lexicon: 'activitypub.field.actor'},
                {name: 'type', lexicon: 'activitypub.field.type'},
                {name: 'createdon', lexicon: 'activitypub.field.createdon'}
            ]
        });
        win.show();
        return true;
    },

    removeInbound: function () {
        this.getSelectionModel().selectRow(this.menu.recordIndex, false);
        this.menu.record.name = [
            Ext.util.Format.htmlEncode(this.menu.record.actor),
            Ext.util.Format.htmlEncode(this.menu.record.type)
        ].filter(Boolean).join(' - ') || this.menu.record.id;
        this.remove(
            'activitypub.inbound_remove_confirm',
            'MatDave\\ActivityPub\\Processors\\Inbound\\Remove'
        );
    },

    removeInbounds: function () {
        var inbounds = this.getSelectedAsList();
        if (!inbounds) {
            return false;
        }

        MODx.msg.confirm({
            title: _('selected_remove'),
            text: _('activitypub.inbound_remove_multiple_confirm'),
            url: this.config.url,
            params: {
                action: 'MatDave\\ActivityPub\\Processors\\Inbound\\RemoveMultiple',
                inbounds: inbounds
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

Ext.reg('activitypub-grid-inbound', activitypub.grid.Inbound);
