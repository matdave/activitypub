activitypub.grid.Reports = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        url: activitypub.config.connectorUrl,
        baseParams: {
            action: 'MatDave\\ActivityPub\\Processors\\Moderation\\GetReports',
            sort: 'createdon',
            dir: 'DESC'
        },
        fields: ['id', 'actor', 'subject', 'target', 'reason', 'status', 'createdon'],
        height: 400,
        paging: true,
        pageSize: 20,
        remoteSort: true,
        sortBy: 'createdon',
        sortDir: 'DESC',
        sm: new Ext.grid.RowSelectionModel({ singleSelect: true }),
        autoExpandColumn: 'reason',
        emptyText: _('activitypub.moderation.empty_reports'),
        columns: [
            { header: _('id'), dataIndex: 'id', width: 50, sortable: true },
            { header: _('activitypub.moderation.reporter'), dataIndex: 'actor', width: 90, sortable: true, renderer: Ext.util.Format.htmlEncode },
            { header: _('activitypub.moderation.remote'), dataIndex: 'subject', width: 180, renderer: Ext.util.Format.htmlEncode },
            { header: _('activitypub.moderation.target'), dataIndex: 'target', width: 180, renderer: Ext.util.Format.htmlEncode },
            { header: _('activitypub.moderation.reason'), dataIndex: 'reason', renderer: Ext.util.Format.htmlEncode },
            { header: _('activitypub.moderation.status'), dataIndex: 'status', width: 90, sortable: true, renderer: this.statusLabel },
            { header: _('activitypub.field.createdon'), dataIndex: 'createdon', width: 140, sortable: true, renderer: Ext.util.Format.htmlEncode }
        ],
        tbar: [
            {
                text: _('activitypub.moderation.view_report'),
                handler: function () {
                    var record = this.selectedReport();
                    if (record) { this.displayReport(record); }
                },
                scope: this
            },
            {
                text: _('activitypub.moderation.mark_reviewed'),
                handler: function () { this.reviewSelected('reviewed'); },
                scope: this
            },
            {
                text: _('activitypub.moderation.mark_dismissed'),
                handler: function () { this.reviewSelected('dismissed'); },
                scope: this
            },
            '->',
            {
                xtype: 'combo',
                mode: 'local',
                triggerAction: 'all',
                editable: false,
                value: '',
                emptyText: _('activitypub.moderation.all_statuses'),
                width: 150,
                store: new Ext.data.SimpleStore({
                    fields: ['value', 'label'],
                    data: [
                        ['', _('activitypub.moderation.all_statuses')],
                        ['open', _('activitypub.moderation.open')],
                        ['reviewed', _('activitypub.moderation.reviewed')],
                        ['dismissed', _('activitypub.moderation.dismissed')]
                    ]
                }),
                valueField: 'value',
                displayField: 'label',
                listeners: {
                    select: function (combo) {
                        this.getStore().baseParams.status = combo.getValue();
                        this.getBottomToolbar().changePage(1);
                    },
                    scope: this
                }
            }
        ]
    });
    activitypub.grid.Reports.superclass.constructor.call(this, config);
};

Ext.extend(activitypub.grid.Reports, MODx.grid.Grid, {
    statusLabel: function (value) {
        var labels = {
            open: 'activitypub.moderation.open',
            reviewed: 'activitypub.moderation.reviewed',
            dismissed: 'activitypub.moderation.dismissed'
        };
        return Ext.util.Format.htmlEncode(labels[value] ? _(labels[value]) : (value || ''));
    },

    getMenu: function () {
        return [
            { text: _('activitypub.moderation.view_report'), handler: this.viewReport },
            { text: _('activitypub.moderation.mark_reviewed'), handler: this.markReviewed },
            { text: _('activitypub.moderation.mark_dismissed'), handler: this.markDismissed }
        ];
    },

    viewReport: function () {
        this.displayReport(this.menu.record);
    },

    selectedReport: function () {
        var selected = this.getSelectionModel().getSelected();
        if (!selected) {
            MODx.msg.alert(_('activitypub.moderation.reports'), _('activitypub.moderation.select_report'));
            return null;
        }
        return selected.data;
    },

    displayReport: function (record) {
        var encode = Ext.util.Format.htmlEncode;
        new Ext.Window({
            title: _('activitypub.moderation.view_report'),
            modal: true,
            width: 700,
            height: 450,
            autoScroll: true,
            bodyStyle: 'padding: 12px; overflow-wrap: anywhere;',
            html: '<strong>' + encode(_('activitypub.moderation.remote')) + ':</strong> ' + encode(record.subject || '') + '<br>' +
                '<strong>' + encode(_('activitypub.moderation.target')) + ':</strong> ' + encode(record.target || '') + '<br>' +
                '<strong>' + encode(_('activitypub.moderation.reason')) + ':</strong><br>' +
                encode(record.reason || '').replace(/\r\n|\r|\n/g, '<br>')
        }).show();
    },

    markReviewed: function () {
        this.review(this.menu.record.id, 'reviewed');
    },

    markDismissed: function () {
        this.review(this.menu.record.id, 'dismissed');
    },

    reviewSelected: function (status) {
        var record = this.selectedReport();
        if (record) {
            this.review(record.id, status);
        }
    },

    review: function (id, status) {
        MODx.Ajax.request({
            url: activitypub.config.connectorUrl,
            params: {
                action: 'MatDave\\ActivityPub\\Processors\\Moderation\\ReviewReport',
                id: id,
                status: status
            },
            listeners: {
                success: { fn: function () { this.refresh(); }, scope: this },
                failure: {
                    fn: function (response) {
                        MODx.msg.alert(_('activitypub.moderation.reports'),
                            Ext.util.Format.htmlEncode((response || {}).message || _('activitypub.moderation.error')));
                    }
                }
            }
        });
    }
});
Ext.reg('activitypub-grid-reports', activitypub.grid.Reports);

activitypub.window.Reports = function (config) {
    config = config || {};
    Ext.apply(config, {
        title: _('activitypub.moderation.reports'),
        modal: true,
        width: 1000,
        height: 500,
        layout: 'fit',
        closeAction: 'close',
        items: [{ xtype: 'activitypub-grid-reports' }]
    });
    activitypub.window.Reports.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.window.Reports, Ext.Window);
Ext.reg('activitypub-window-reports', activitypub.window.Reports);