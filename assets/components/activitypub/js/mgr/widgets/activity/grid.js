activitypub.grid.Activity = function (config) {
    config = config || {};
    this.sm = new Ext.grid.CheckboxSelectionModel();

    Ext.applyIf(config, {
        url: activitypub.config.connectorUrl,
        baseParams: {
            action: 'MatDave\\ActivityPub\\Processors\\Activity\\GetList',
            sort: 'createdon',
            dir: 'desc'
        },
        fields: [
            'id',
            'actor',
            'resource',
            'type',
            'summary',
            'content',
            'public',
            'sensitive',
            'createdon',
            'actor_username',
            'actor_deletedon',
            'resource_pagetitle',
            'status_excerpt',
            'status_audience'
        ],
        autoHeight: true,
        paging: true,
        remoteSort: true,
        sortBy: 'createdon',
        sortDir: 'DESC',
        autoExpandColumn: 'summary',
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
                sortable: true
            },
            {
                header: _('activitypub.field.createdon'),
                dataIndex: 'createdon',
                width: 140,
                sortable: true
            },
            {
                header: _('activitypub.field.summary'),
                dataIndex: 'summary',
                sortable: true,
                renderer: function (value, metaData, record) {
                    if (value) {
                        return Ext.util.Format.htmlEncode(value);
                    }
                    var excerpt = record.get('status_excerpt');
                    return excerpt ? Ext.util.Format.htmlEncode(excerpt) : '';
                }
            },
            {
                header: _('activitypub.field.actor'),
                dataIndex: 'actor_username',
                width: 140,
                sortable: true,
                renderer: function (value, metaData, record) {
                    if (!value) {
                        return Ext.util.Format.htmlEncode(_('activitypub.actor_removed'));
                    }
                    var label = Ext.util.Format.htmlEncode(value);
                    if (record.get('actor_deletedon')) {
                        label += ' ' + Ext.util.Format.htmlEncode(_('activitypub.actor_pending_deletion'));
                    }
                    return label;
                }
            },
            {
                header: _('activitypub.field.pagetitle'),
                dataIndex: 'resource_pagetitle',
                sortable: true,
                hidden: true,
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
        ],
        tbar: this.getTbar(config)
    });

    activitypub.grid.Activity.superclass.constructor.call(this, config);

    this.getSelectionModel().on('selectionchange', this.updateBulkButton, this);
};

Ext.extend(activitypub.grid.Activity, MODx.grid.Grid, {
    getTbar: function () {
        return [
            {
                text: _('selected_remove'),
                itemId: 'activitypub-activity-remove-multiple',
                handler: this.removeActivities,
                disabled: true
            }
        ];
    },

    updateBulkButton: function () {
        var button = this.getTopToolbar().getComponent('activitypub-activity-remove-multiple');
        if (button) {
            button.setDisabled(this.getSelectionModel().getSelections().length === 0);
        }
    },

    getMenu: function () {
        return [
            {
                text: _('activitypub.activity.view_payload'),
                handler: this.viewPayload
            },
            '-',
            {
                text: _('remove'),
                handler: this.removeActivity
            },
            {
                text: _('selected_remove'),
                handler: this.removeActivities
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
                {name: 'action', lexicon: 'activitypub.field.type'},
                {name: 'resource_pagetitle', lexicon: 'activitypub.field.pagetitle'},
                {name: 'createdon', lexicon: 'activitypub.field.createdon'}
            ]
        });
        win.show();
        return true;
    },

    removeActivity: function () {
        this.getSelectionModel().selectRow(this.menu.recordIndex, false);
        this.menu.record.name = Ext.util.Format.htmlEncode(
            this.menu.record.summary || this.menu.record.type || this.menu.record.id
        );
        this.remove(
            'activitypub.activity_remove_confirm',
            'MatDave\\ActivityPub\\Processors\\Activity\\Remove'
        );
    },

    removeActivities: function () {
        var activities = this.getSelectedAsList();
        if (!activities) {
            return false;
        }

        MODx.msg.confirm({
            title: _('selected_remove'),
            text: _('activitypub.activity_remove_multiple_confirm'),
            url: this.config.url,
            params: {
                action: 'MatDave\\ActivityPub\\Processors\\Activity\\RemoveMultiple',
                activities: activities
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

Ext.reg('activitypub-grid-activity', activitypub.grid.Activity);
