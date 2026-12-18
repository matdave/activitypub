// The Posts section of the My ActivityPub page: a plain-text composer and the
// caller's own statuses. Everything actor-related arrives in
// activitypub.config.account (actor id, max length, audience options); no id
// or label is hardcoded here. The server forces the caller's own actor and
// remains the authority on validation and ownership.
activitypub.account = activitypub.account || {};

activitypub.combo.AccountPostAudience = function (config) {
    config = config || {};
    var audiences = (activitypub.config.account || {}).audiences || [];
    var data = [];
    for (var i = 0; i < audiences.length; i++) {
        data.push([audiences[i].label, audiences[i].value]);
    }
    Ext.applyIf(config, {
        name: 'activitypub_account_post_audience',
        hiddenName: 'activitypub_account_post_audience',
        displayField: 'label',
        valueField: 'value',
        store: new Ext.data.SimpleStore({
            fields: ['label', 'value'],
            data: data
        }),
        fieldLabel: _('activitypub.resource.audience'),
        mode: 'local',
        triggerAction: 'all',
        editable: false,
        forceSelection: true,
        typeAhead: false,
        selectOnFocus: false,
        preventRender: true,
        allowBlank: false,
        value: config.value || 'public',
        emptyText: _('activitypub.combo.empty.directive')
    });
    activitypub.combo.AccountPostAudience.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.combo.AccountPostAudience, MODx.combo.ComboBox);
Ext.reg('activitypub-combo-account-post-audience', activitypub.combo.AccountPostAudience);

activitypub.account.postAudienceLabel = function (value) {
    var audiences = (activitypub.config.account || {}).audiences || [];
    for (var i = 0; i < audiences.length; i++) {
        if (audiences[i].value === value) {
            return Ext.util.Format.htmlEncode(audiences[i].label);
        }
    }
    return Ext.util.Format.htmlEncode(value || '');
};

activitypub.grid.AccountPosts = function (config) {
    config = config || {};

    Ext.applyIf(config, {
        url: activitypub.config.connectorUrl,
        id: 'activitypub-account-posts-grid',
        baseParams: {
            action: 'MatDave\\ActivityPub\\Processors\\Status\\GetList',
            sort: 'createdon',
            dir: 'desc'
        },
        fields: [
            'id',
            'excerpt',
            'audience',
            'createdon',
            'editedon',
            'deleted'
        ],
        autoHeight: true,
        paging: true,
        remoteSort: true,
        sortBy: 'createdon',
        sortDir: 'DESC',
        autoExpandColumn: 'excerpt',
        emptyText: _('activitypub.status.empty'),
        columns: [
            {
                header: _('id'),
                dataIndex: 'id',
                hidden: true
            },
            {
                header: _('activitypub.status.column_excerpt'),
                dataIndex: 'excerpt'
            },
            {
                header: _('activitypub.resource.audience'),
                dataIndex: 'audience',
                width: 120,
                renderer: activitypub.account.postAudienceLabel
            },
            {
                header: _('activitypub.field.createdon'),
                dataIndex: 'createdon',
                width: 150,
                sortable: true
            },
            {
                header: _('activitypub.field.editedon'),
                dataIndex: 'editedon',
                width: 150
            }
        ]
    });

    activitypub.grid.AccountPosts.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.grid.AccountPosts, MODx.grid.Grid, {
    getMenu: function () {
        return [
            {
                text: _('activitypub.status.edit'),
                handler: this.editPost
            },
            '-',
            {
                text: _('activitypub.status.delete'),
                handler: this.deletePost
            }
        ];
    },

    editPost: function () {
        var posts = Ext.getCmp('activitypub-account-posts');
        if (posts) {
            posts.loadPost(this.menu.record.id);
        }
        return true;
    },

    deletePost: function () {
        var record = this.menu.record;
        MODx.msg.confirm({
            title: _('activitypub.status.delete'),
            text: _('activitypub.status.delete_confirm'),
            url: this.config.url,
            params: {
                action: 'MatDave\\ActivityPub\\Processors\\Status\\Delete',
                id: record.id
            },
            listeners: {
                success: {
                    fn: function (response) {
                        MODx.msg.status({
                            title: _('activitypub.status.delete'),
                            message: (response && response.message) || _('activitypub.status.msg_deleted'),
                            delay: 3
                        });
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
Ext.reg('activitypub-account-posts-grid', activitypub.grid.AccountPosts);

activitypub.panel.AccountPosts = function (config) {
    config = config || {};
    var account = activitypub.config.account || {};
    this.maxLength = parseInt(account.maxLength, 10) || 5000;
    this.editingId = 0;

    Ext.apply(config, {
        id: 'activitypub-account-posts',
        border: false,
        items: [{
            xtype: 'form',
            id: 'activitypub-account-post-composer',
            border: false,
            items: [
                {
                    xtype: 'panel',
                    border: false,
                    html: '<p class="panel-desc">' +
                        Ext.util.Format.htmlEncode(_('activitypub.status.composer_desc')) +
                        '</p>'
                },
                {
                    layout: 'form',
                    cls: 'main-wrapper',
                    defaults: {anchor: '100%'},
                    items: [
                        {
                            xtype: Ext.ComponentMgr.isRegistered('modx-texteditor') ? 'modx-texteditor' : 'textarea',
                            mimeType: 'text/plain',
                            id: 'activitypub-account-post-content',
                            fieldLabel: _('activitypub.status.content'),
                            grow: true,
                            growMin: 80,
                            growMax: 240,
                            enableKeyEvents: true,
                            allowBlank: true,
                            selectOnFocus: false,
                            listeners: {
                                keyup: {fn: this.updateCounter, scope: this},
                                change: {fn: this.updateCounter, scope: this}
                            }
                        },
                        {
                            xtype: 'activitypub-combo-account-post-audience',
                            id: 'activitypub-account-post-audience'
                        },
                        {
                            xtype: 'panel',
                            border: false,
                            html: '<div id="activitypub-account-post-counter" class="panel-desc"></div>'
                        }
                    ],
                    bbar: [
                        {
                            xtype: 'button',
                            cls: 'primary-button',
                            id: 'activitypub-account-post-submit',
                            text: _('activitypub.status.post'),
                            handler: this.submit,
                            scope: this
                        },
                        {
                            xtype: 'button',
                            id: 'activitypub-account-post-cancel',
                            text: _('activitypub.status.cancel'),
                            hidden: true,
                            handler: this.cancel,
                            scope: this
                        }
                    ]
                },
                {
                    layout: "form",
                    cls: "main-wrapper",
                    items: [
                        {
                            xtype: 'activitypub-account-posts-grid',
                        }
                    ]
                }

            ]
        }]
    });

    activitypub.panel.AccountPosts.superclass.constructor.call(this, config);
    this.on('afterrender', this.updateCounter, this);
};
Ext.extend(activitypub.panel.AccountPosts, Ext.Panel, {
    getContentField: function () {
        return Ext.getCmp('activitypub-account-post-content');
    },

    getAudienceField: function () {
        return Ext.getCmp('activitypub-account-post-audience');
    },

    updateCounter: function () {
        var counter = Ext.get('activitypub-account-post-counter');
        if (!counter) {
            return;
        }
        var field = this.getContentField();
        var length = field && field.getValue ? String(field.getValue() || '').length : 0;
        var remaining = this.maxLength - length;
        var colour = remaining < 0 ? '#b32d2e' : '#666';
        counter.update('<span style="color: ' + colour + ';">' +
            Ext.util.Format.htmlEncode(_('activitypub.status.counter')) + ' ' +
            remaining + ' / ' + this.maxLength +
            '</span>');
    },

    submit: function () {
        var content = this.getContentField() ? String(this.getContentField().getValue() || '') : '';
        var audience = this.getAudienceField() ? this.getAudienceField().getValue() : 'public';
        if (content.trim() === '') {
            MODx.msg.alert(_('activitypub.status.post'), _('activitypub.status.err_empty'));
            return;
        }
        if (content.length > this.maxLength) {
            MODx.msg.alert(_('activitypub.status.post'), _('activitypub.status.err_too_long'));
            return;
        }

        var params = {
            action: this.editingId
                ? 'MatDave\\ActivityPub\\Processors\\Status\\Update'
                : 'MatDave\\ActivityPub\\Processors\\Status\\Create',
            content: content,
            audience: audience
        };
        if (this.editingId) {
            params.id = this.editingId;
        }

        MODx.Ajax.request({
            url: activitypub.config.connectorUrl,
            params: params,
            listeners: {
                success: {fn: this.onSaved, scope: this},
                failure: {
                    fn: function (response) {
                        MODx.msg.alert(
                            _('activitypub.status.post'),
                            (response && response.message) || _('activitypub.status.err_save')
                        );
                    },
                    scope: this
                }
            }
        });
    },

    onSaved: function (response) {
        var object = (response && response.object) || {};
        var wasEditing = this.editingId > 0;
        var message;
        if (wasEditing) {
            message = object.changed === false
                ? _('activitypub.status.msg_unchanged')
                : _('activitypub.status.msg_updated');
        } else {
            message = (response && response.message) || _('activitypub.status.msg_created');
        }
        MODx.msg.status({
            title: _('activitypub.status.post'),
            message: message,
            delay: 3
        });
        this.cancel();
        var form = Ext.getCmp('activitypub-account-post-content');
        if (form) {
            form.reset();
        }
        var grid = Ext.getCmp('activitypub-account-posts-grid');
        if (grid) {
            grid.refresh();
        }
        MODx.fireEvent('ready');
    },

    loadPost: function (id) {
        MODx.Ajax.request({
            url: activitypub.config.connectorUrl,
            params: {
                action: 'MatDave\\ActivityPub\\Processors\\Status\\Get',
                id: id
            },
            listeners: {
                success: {
                    fn: function (response) {
                        var object = (response && response.object) || {};
                        this.editingId = object.id;
                        var content = this.getContentField();
                        if (content) {
                            content.setValue(object.content || '');
                        }
                        var audience = this.getAudienceField();
                        if (audience) {
                            audience.setValue(object.audience || 'public');
                        }
                        var submit = Ext.getCmp('activitypub-account-post-submit');
                        if (submit) {
                            submit.setText(_('activitypub.status.update'));
                        }
                        var cancel = Ext.getCmp('activitypub-account-post-cancel');
                        if (cancel) {
                            cancel.show();
                        }
                        this.updateCounter();
                        MODx.fireEvent('ready');
                    },
                    scope: this
                },
                failure: {
                    fn: function (response) {
                        MODx.msg.alert(
                            _('activitypub.status.post'),
                            (response && response.message) || _('activitypub.status.err_nfs')
                        );
                    },
                    scope: this
                }
            }
        });
    },

    cancel: function () {
        this.editingId = 0;
        var content = this.getContentField();
        if (content) {
            content.setValue('');
        }
        var audience = this.getAudienceField();
        if (audience) {
            audience.setValue('public');
        }
        var submit = Ext.getCmp('activitypub-account-post-submit');
        if (submit) {
            submit.setText(_('activitypub.status.post'));
        }
        var cancel = Ext.getCmp('activitypub-account-post-cancel');
        if (cancel) {
            cancel.hide();
        }
        this.updateCounter();
    }
});
Ext.reg('activitypub-account-posts', activitypub.panel.AccountPosts);
