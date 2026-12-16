// The Linked account tab of the My ActivityPub page: paste an instance host and
// an access token, verify it, and manage the stored link. The server owns the
// verification and the encryption; this panel only renders the summary it
// receives (never a token) and shows classified errors inline.
activitypub.panel.AccountLinked = function (config) {
    config = config || {};
    var esc = function (value) {
        return Ext.util.Format.htmlEncode(value === null || value === undefined ? '' : String(value));
    };

    Ext.apply(config, {
        border: false,
        id: 'activitypub-account-linked',
        cls: 'main-wrapper',
        items: [
            {
                xtype: 'panel',
                border: false,
                cls: 'panel-desc',
                html: '<p>' + esc(_('activitypub.credential.help')) + '</p>'
            },
            {
                xtype: 'form',
                id: 'activitypub-credential-form',
                border: false,
                layout: 'form',
                defaults: {anchor: '100%'},
                style: {marginTop: '10px'},
                items: [
                    {
                        xtype: 'textfield',
                        id: 'activitypub-credential-instance',
                        fieldLabel: _('activitypub.credential.instance'),
                        description: esc(_('activitypub.credential.instance_desc')),
                        emptyText: 'mastodon.social',
                        allowBlank: false
                    },
                    {
                        xtype: 'textfield',
                        id: 'activitypub-credential-token',
                        inputType: 'password',
                        fieldLabel: _('activitypub.credential.token'),
                        description: esc(_('activitypub.credential.token_desc')),
                        allowBlank: false
                    },
                    {
                        xtype: 'button',
                        text: _('activitypub.credential.link'),
                        handler: function () {
                            this.link();
                        },
                        scope: this
                    }
                ]
            },
            {
                xtype: 'panel',
                id: 'activitypub-credential-error',
                border: false,
                hidden: true,
                html: ''
            },
            {
                xtype: 'panel',
                id: 'activitypub-credential-summary',
                border: false,
                hidden: true,
                html: ''
            },
            {
                xtype: 'checkbox',
                id: 'activitypub-credential-enabled',
                boxLabel: _('activitypub.credential.enabled'),
                description: esc(_('activitypub.credential.enabled_desc')),
                hidden: true,
                listeners: {
                    check: {
                        fn: function (field, checked) {
                            if (this.syncing) {
                                return;
                            }
                            this.saveEnabled(checked);
                        },
                        scope: this
                    }
                }
            },
            {
                xtype: 'button',
                id: 'activitypub-credential-unlink',
                text: _('activitypub.credential.unlink'),
                hidden: true,
                style: {marginTop: '10px'},
                handler: function () {
                    this.unlink();
                },
                scope: this
            }
        ]
    });
    activitypub.panel.AccountLinked.superclass.constructor.call(this, config);

    this.summary = config.summary || {};
    this.on('afterrender', function () {
        this.renderSummary(this.summary);
    }, this);
};
Ext.extend(activitypub.panel.AccountLinked, MODx.Panel, {
    esc: function (value) {
        return Ext.util.Format.htmlEncode(value === null || value === undefined ? '' : String(value));
    },

    renderSummary: function (summary) {
        this.summary = summary || {};
        var linked = this.summary.linked === true;
        var form = Ext.getCmp('activitypub-credential-form');
        var panel = Ext.getCmp('activitypub-credential-summary');
        var enabled = Ext.getCmp('activitypub-credential-enabled');
        var unlink = Ext.getCmp('activitypub-credential-unlink');

        if (form) {
            if (linked) {
                form.hide();
                var token = Ext.getCmp('activitypub-credential-token');
                if (token) {
                    token.setValue('');
                }
            } else {
                form.show();
            }
        }
        if (enabled) {
            this.syncing = true;
            enabled.setValue(this.summary.enabled === true);
            this.syncing = false;
            if (linked) {
                enabled.show();
            } else {
                enabled.hide();
            }
        }
        if (unlink) {
            if (linked) {
                unlink.show();
            } else {
                unlink.hide();
            }
        }
        if (panel) {
            if (linked) {
                panel.update(this.summaryHtml());
                panel.show();
            } else {
                panel.update('');
                panel.hide();
            }
        }
    },

    summaryHtml: function () {
        var esc = this.esc;
        var handle = this.summary.handle || '';
        if (handle === '' && this.summary.acct && this.summary.instance) {
            handle = this.summary.acct.replace(/^@/, '') + '@' + this.summary.instance;
        }
        var html = '<div style="padding: 10px 12px; border: 1px solid #b6d4e8; background: #eef7fc;">';
        var avatar = String(this.summary.avatar || '');
        if (/^https:\/\//i.test(avatar)) {
            html += '<img src="' + esc(avatar) + '" alt="" style="float: left; width: 48px; height: 48px; margin-right: 12px;" />';
        }
        html += '<div style="font-weight: bold;">@' + esc(handle) + '</div>';
        if (this.summary.display_name) {
            html += '<div>' + esc(this.summary.display_name) + '</div>';
        }
        if (this.summary.verifiedon) {
            var verified = new Date(parseInt(this.summary.verifiedon, 10) * 1000);
            if (!isNaN(verified.getTime())) {
                html += '<div style="color: #666;">' + esc(_('activitypub.credential.verified')) + ': ' +
                    esc(Ext.util.Format.date(verified, 'Y-m-d H:i')) + '</div>';
            }
        }
        if (this.summary.invalid) {
            html += '<div style="margin-top: 8px; padding: 6px 8px; border: 1px solid #d98b8b; background: #fdf0f0; color: #8a2b2b;">' +
                esc(_('activitypub.credential.invalid')) +
            '</div>';
        }
        html += '<div style="margin-top: 8px; color: #444;">' +
            esc(_('activitypub.credential.crosspost_help')) +
        '</div>';
        html += '</div>';

        return html;
    },

    link: function () {
        var instance = Ext.getCmp('activitypub-credential-instance');
        var token = Ext.getCmp('activitypub-credential-token');
        var host = instance ? Ext.util.Format.trim(instance.getValue() || '') : '';
        var secret = token ? Ext.util.Format.trim(token.getValue() || '') : '';

        if (host === '' || secret === '') {
            this.showError(_('activitypub.credential.err_token'));
            return;
        }

        MODx.Ajax.request({
            url: activitypub.config.connectorUrl,
            method: 'POST',
            params: {
                action: 'MatDave\\ActivityPub\\Processors\\Credential\\Link',
                instance: host,
                token: secret
            },
            listeners: {
                success: {
                    fn: function (response) {
                        this.clearError();
                        if (token) {
                            token.setValue('');
                        }
                        this.renderSummary((response || {}).object || {});
                    },
                    scope: this
                },
                failure: {
                    fn: function (response) {
                        this.showError((response || {}).message || _('activitypub.credential.err_unreachable'));
                    },
                    scope: this
                }
            }
        });
    },

    saveEnabled: function (checked) {
        MODx.Ajax.request({
            url: activitypub.config.connectorUrl,
            method: 'POST',
            params: {
                action: 'MatDave\\ActivityPub\\Processors\\Credential\\SetEnabled',
                enabled: checked ? '1' : '0'
            },
            listeners: {
                success: {
                    fn: function (response) {
                        this.clearError();
                        this.renderSummary((response || {}).object || {});
                    },
                    scope: this
                },
                failure: {
                    fn: function (response) {
                        this.showError((response || {}).message || _('activitypub.credential.err_save'));
                        this.renderSummary(this.summary);
                    },
                    scope: this
                }
            }
        });
    },

    unlink: function () {
        MODx.msg.confirm({
            title: _('activitypub.credential.unlink_confirm_title'),
            text: _('activitypub.credential.unlink_confirm'),
            url: activitypub.config.connectorUrl,
            params: {
                action: 'MatDave\\ActivityPub\\Processors\\Credential\\Unlink'
            },
            listeners: {
                success: {
                    fn: function () {
                        this.clearError();
                        this.renderSummary({linked: false});
                    },
                    scope: this
                },
                failure: {
                    fn: function (response) {
                        this.showError((response || {}).message || _('activitypub.credential.err_save'));
                    },
                    scope: this
                }
            }
        });
    },

    showError: function (message) {
        var panel = Ext.getCmp('activitypub-credential-error');
        if (!panel) {
            return;
        }
        panel.update(
            '<p style="padding: 8px 12px; border: 1px solid #d98b8b; background: #fdf0f0; color: #8a2b2b;">' +
                this.esc(message) +
            '</p>'
        );
        panel.show();
    },

    clearError: function () {
        var panel = Ext.getCmp('activitypub-credential-error');
        if (panel) {
            panel.update('');
            panel.hide();
        }
    }
});
Ext.reg('activitypub-account-linked', activitypub.panel.AccountLinked);
