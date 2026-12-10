// The ActivityPub tab of the resource edit form: per-post audience,
// hashtags, exclude state, and inbound post activity (replies, likes,
// shares). The plugin on OnDocFormPrerender registers this file, injects
// the activitypub.config blob (resource id, the stored ap_resource state,
// connector, the actions the post-activity viewer calls) and adds the tab
// itself, whose body is the activitypub-resource-tab widget below.
//
// The fields submit with the resource form: the resource FormPanel
// serializes the whole <form> DOM on save (Ext 3.4 BasicForm.getValues →
// serializeForm), so every rendered control inside modx-resource-tabs is
// sent. The combo keeps its value in the hidden input Ext 3.4 creates for
// hiddenName — the display input loses its name there (submitValue false),
// so the POST carries the option value, never the display label. The
// exclude state lives in a hidden input the checkbox toggles: an unchecked
// DOM checkbox is never serialized, so a plain checkbox would make an
// uncheck indistinguishable from "the tab was not on the form".

activitypub.combo.Audience = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        name: 'activitypub_audience',
        hiddenName: 'activitypub_audience',
        hiddenId: 'activitypub-audience-hidden',
        fieldLabel: _('activitypub.resource.audience'),
        // keep the labels in sync with the audience levels of the
        // ap_resource row (Public==public||Unlisted==unlisted||Followers==followers)
        store: new Ext.data.SimpleStore({
            fields: ['label', 'value'],
            data: [
                ['Public', 'public'],
                ['Unlisted', 'unlisted'],
                ['Followers', 'followers'],
            ],
        }),
        displayField: 'label',
        valueField: 'value',
        width: 400,
        mode: 'local',
        triggerAction: 'all',
        editable: false,
        forceSelection: true,
        typeAhead: false,
        selectOnFocus: false,
        preventRender: true,
        enableKeyEvents: true,
        allowBlank: true,
        value: config.audience || 'public',
        emptyText: _('activitypub.combo.empty.directive'),
    });
    activitypub.combo.Audience.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.combo.Audience, MODx.combo.ComboBox);
Ext.reg('activitypub-combo-audience', activitypub.combo.Audience);

activitypub.field.Hashtags = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        name: 'activitypub_hashtags',
        fieldLabel: _('activitypub.resource.hashtags'),
        // no placeholder text here: Ext 3 renders the placeholder as the
        // input's value, and the resource form serializes the raw form DOM —
        // the hint would post as a value (the static desc paragraph in
        // activitypub.panel.Resource carries it instead)
        selectOnFocus: false,
        preventRender: true,
        enableKeyEvents: true,
        allowBlank: true,
        value: config.hashtags || '',
    });
    activitypub.field.Hashtags.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.field.Hashtags, Ext.form.TextField);
Ext.reg('activitypub-field-hashtags', activitypub.field.Hashtags);

// The exclude checkbox of the tab: the visible checkbox carries no name, a
// hidden input named activitypub_exclude holds '0'/'1' so the POST carries
// the exclude state whether the checkbox is checked or not.
activitypub.field.Exclude = function (config) {
    config = config || {};
    var checked = !!parseInt(config.exclude || 0, 10);
    Ext.applyIf(config, {
        layout: 'form',
        border: false,
        preventRender: true,
        defaults: { border: false },
        items: [{
            xtype: 'hidden',
            name: 'activitypub_exclude',
            value: checked ? '1' : '0',
            ref: '../excludeValue',
        }, {
            xtype: 'checkbox',
            boxLabel: _('activitypub.resource.exclude'),
            checked: checked,
            preventRender: true,
            listeners: {
                check: function (cb, checked) {
                    var hidden = cb.findParentByType('activitypub-field-exclude');
                    if (hidden && hidden.excludeValue) {
                        hidden.excludeValue.setValue(checked ? '1' : '0');
                    }
                },
            },
        }],
    });
    activitypub.field.Exclude.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.field.Exclude, Ext.Container);
Ext.reg('activitypub-field-exclude', activitypub.field.Exclude);

// Type filter combo for post interactions (Create/Reply, Like, Announce/Share)
activitypub.combo.ResourceActivityType = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        name: 'activitypub_type_filter',
        hiddenName: 'activitypub_type_filter',
        displayField: 'label',
        valueField: 'value',
        store: new Ext.data.SimpleStore({
            fields: ['label', 'value'],
            data: [
                [_('activitypub.filter.all') || 'All', ''],
                [_('activitypub.resource.type_reply') || 'Reply', 'Create'],
                [_('activitypub.resource.type_like') || 'Like', 'Like'],
                [_('activitypub.resource.type_share') || 'Share', 'Announce'],
            ],
        }),
        mode: 'local',
        triggerAction: 'all',
        editable: false,
        selectOnFocus: false,
        preventRender: true,
        forceSelection: true,
        emptyText: _('activitypub.field.type'),
        width: 140,
    });
    activitypub.combo.ResourceActivityType.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.combo.ResourceActivityType, MODx.combo.ComboBox);
Ext.reg('activitypub-combo-resource-activity-type', activitypub.combo.ResourceActivityType);

// The post-activity viewer grid scoped to the current resource
activitypub.grid.ResourceActivity = function (config) {
    config = config || {};
    var resourceId = config.resource || (activitypub.config && activitypub.config.resource ? activitypub.config.resource.id : 0);

    Ext.applyIf(config, {
        id: 'activitypub-grid-resource-activity-' + resourceId,
        url: activitypub.config.connectorUrl,
        baseParams: {
            action: 'MatDave\\ActivityPub\\Processors\\Inbound\\GetList',
            resource: resourceId,
        },
        fields: [
            'id',
            'actor',
            'type',
            'remoteid',
            'target',
            'resource',
            'resource_pagetitle',
            'createdon',
        ],
        autoHeight: true,
        paging: true,
        pageSize: 10,
        remoteSort: false,
        emptyText: _('activitypub.resource.no_activity'),
        columns: [
            {
                header: _('activitypub.field.type'),
                dataIndex: 'type',
                width: 90,
                sortable: true,
                renderer: function (val) {
                    if (val === 'Create') return _('activitypub.resource.type_reply') || 'Reply';
                    if (val === 'Like') return _('activitypub.resource.type_like') || 'Like';
                    if (val === 'Announce') return _('activitypub.resource.type_share') || 'Share';
                    return Ext.util.Format.htmlEncode(val);
                },
            },
            {
                header: _('activitypub.field.actor'),
                dataIndex: 'actor',
                width: 200,
                sortable: true,
                renderer: function (val) {
                    if (!val) return '';
                    var esc = Ext.util.Format.htmlEncode(val);
                    if (val.indexOf('http://') === 0 || val.indexOf('https://') === 0) {
                        return '<a href="' + esc + '" target="_blank" rel="noopener noreferrer">' + esc + '</a>';
                    }
                    return esc;
                },
            },
            {
                header: _('activitypub.field.target'),
                dataIndex: 'target',
                width: 220,
                renderer: function (val, meta, rec) {
                    var target = val || (rec && rec.data ? rec.data.remoteid : '') || '';
                    if (!target) return '';
                    var esc = Ext.util.Format.htmlEncode(target);
                    if (target.indexOf('http://') === 0 || target.indexOf('https://') === 0) {
                        return '<a href="' + esc + '" target="_blank" rel="noopener noreferrer">' + esc + '</a>';
                    }
                    return esc;
                },
            },
            {
                header: _('activitypub.field.createdon'),
                dataIndex: 'createdon',
                width: 130,
                sortable: true,
            },
        ],
        tbar: this.getTbar(config),
    });

    activitypub.grid.ResourceActivity.superclass.constructor.call(this, config);

    this.getStore().on('load', this.updateSummaryCounts, this);
};

Ext.extend(activitypub.grid.ResourceActivity, MODx.grid.Grid, {
    getTbar: function () {
        return [
            {
                xtype: 'activitypub-combo-resource-activity-type',
                itemId: 'activitypub-resource-type-filter',
                emptyText: _('activitypub.field.type'),
                listeners: {
                    select: this.filterType,
                    scope: this,
                },
            },
            '->',
            {
                xtype: 'textfield',
                itemId: 'activitypub-resource-activity-search',
                emptyText: _('search'),
                listeners: {
                    change: {
                        fn: this.search,
                        scope: this,
                        buffer: 500,
                    },
                    render: {
                        fn: function (cmp) {
                            new Ext.KeyMap(cmp.getEl(), {
                                key: Ext.EventObject.ENTER,
                                fn: function () {
                                    this.blur();
                                    return true;
                                },
                                scope: cmp,
                            });
                        },
                        scope: this,
                    },
                },
            },
            {
                xtype: 'button',
                text: _('activitypub.filter.clear') || 'Clear',
                handler: this.clearFilters,
                scope: this,
            },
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

    clearFilters: function () {
        var tb = this.getTopToolbar();
        var typeCmp = tb.getComponent('activitypub-resource-type-filter');
        if (typeCmp) typeCmp.reset();
        var searchCmp = tb.getComponent('activitypub-resource-activity-search');
        if (searchCmp) searchCmp.reset();
        this.getStore().baseParams.type = '';
        this.getStore().baseParams.query = '';
        this.getBottomToolbar().changePage(1);
    },

    updateSummaryCounts: function (store) {
        var resourceId = this.config.resource;
        var el = Ext.get('activitypub-resource-counts-' + resourceId);
        if (!el) return;

        var total = store.getTotalCount ? store.getTotalCount() : store.getCount();
        if (total === 0) {
            el.update('<span class="activitypub-count-empty" style="color: #666; font-weight: normal;">' + _('activitypub.resource.no_activity') + '</span>');
            return;
        }

        var replies = 0, likes = 0, shares = 0;
        store.each(function (rec) {
            var type = rec.get('type');
            if (type === 'Create') replies++;
            else if (type === 'Like') likes++;
            else if (type === 'Announce') shares++;
        });

        var summaryText = _('activitypub.resource.replies') + ': ' + replies +
            ' &nbsp;&middot;&nbsp; ' + _('activitypub.resource.likes') + ': ' + likes +
            ' &nbsp;&middot;&nbsp; ' + _('activitypub.resource.shares') + ': ' + shares +
            ' &nbsp;&middot;&nbsp; ' + _('activitypub.resource.total_interactions') + ': ' + total;

        el.update('<span class="activitypub-count-summary">' + summaryText + '</span>');
    },
});
Ext.reg('activitypub-grid-resource-activity', activitypub.grid.ResourceActivity);

// The tab body containing the exclude checkbox, the audience/hashtags
// settings and the post-activity viewer.
activitypub.panel.Resource = function (config) {
    config = config || {};
    var resourceId = config.resource || (activitypub.config && activitypub.config.resource ? activitypub.config.resource.id : 0);
    var excluded = !!parseInt(config.exclude || 0, 10);
    var banner = excluded
        ? '<div class="activitypub-excluded-banner" style="margin: 0 0 10px 0; padding: 6px 10px; background: #fff8e1; border: 1px solid #e0c97f; color: #7a5c00;">' +
          '&#9888; ' + _('activitypub.resource.excluded') + '</div>'
        : '';
    Ext.applyIf(config, {
        layout: 'form',
        labelAlign: 'top',
        labelSeparator: '',
        autoHeight: true,
        border: false,
        defaults: {
            border: false,
            msgTarget: 'under',
        },
        items: [{
            html: '<p>' + _('activitypub.resource.audience_desc') + '</p>',
            cls: 'panel-desc ls-panel-desc',
            preventRender: true,
        }, {
            html: banner,
            cls: 'activitypub-excluded-banner-wrap',
            preventRender: true,
        }, {
            xtype: 'activitypub-combo-audience',
            audience: config.audience || 'public',
        }, {
            html: '<p>' + _('activitypub.resource.hashtags_desc') + '</p>',
            cls: 'panel-desc ls-panel-desc',
            preventRender: true,
        }, {
            xtype: 'activitypub-field-hashtags',
            hashtags: config.hashtags || '',
        }, {
            xtype: 'activitypub-field-exclude',
            exclude: excluded,
        }, {
            html: '<div style="margin: 20px 0 10px 0;">' +
                  '<h4 style="font-weight: bold; margin-bottom: 4px;">' + _('activitypub.resource.activity_title') + '</h4>' +
                  '<p class="panel-desc ls-panel-desc">' + _('activitypub.resource.activity_desc') + '</p>' +
                  '<div id="activitypub-resource-counts-' + resourceId + '" style="margin-top: 8px; font-weight: 600;"></div>' +
                  '</div>',
            cls: 'activitypub-activity-summary',
            preventRender: true,
        }, {
            xtype: 'activitypub-grid-resource-activity',
            resource: resourceId,
            preventRender: true,
        }],
    });
    activitypub.panel.Resource.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.panel.Resource, Ext.Panel);
Ext.reg('activitypub-resource-tab', activitypub.panel.Resource);
