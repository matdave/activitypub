// The Linked account tab of the My ActivityPub page: paste an instance host and
// an access token, verify it, and manage the stored link. The server owns the
// verification and the encryption; this panel only renders the summary it
// receives (never a token) and shows classified errors inline.
activitypub.panel.AccountCredential = function (config) {
    config = config || {};
    var esc = function (value) {
        return Ext.util.Format.htmlEncode(value === null || value === undefined ? '' : String(value));
    };
    var summary = config.summary || {};
    var linked = summary.linked === true;

    Ext.apply(config, {
        border: false,
        id: 'activitypub-account-credential',
        items: [
            {
                xtype: 'form',
                id: 'activitypub-account-credential-form',
                border: false,
                layout: 'form',
                hidden: linked,
                style: {marginTop: '10px'},
                items: [
                    {
                        xtype: 'textfield',
                        id: 'activitypub-account-credential-instance',
                        fieldLabel: _('activitypub.credential.instance'),
                        description: esc(_('activitypub.credential.instance_desc')),
                        emptyText: 'mastodon.social',
                        allowBlank: false,
                        anchor: '100%',
                        enableKeyEvents: true,
                        listeners: {
                            change: {fn: this.updateInstanceHelp, scope: this},
                            keyup: {fn: this.updateInstanceHelp, scope: this}
                        }
                    },
                    {
                        xtype: 'panel',
                        id: 'activitypub-account-credential-instance-help',
                        border: false,
                        hidden: true,
                        html: ''
                    },
                    {
                        xtype: 'textfield',
                        id: 'activitypub-account-credential-token',
                        inputType: 'password',
                        fieldLabel: _('activitypub.credential.token'),
                        description: esc(_('activitypub.credential.token_desc')),
                        allowBlank: false,
                        anchor: '100%'
                    },
                    {
                        xtype: 'button',
                        text: _('activitypub.credential.link'),
                        cls: 'primary-button',
                        style: {marginTop: '10px'},
                        handler: function () {
                            this.link();
                        },
                        scope: this
                    }
                ]
            },
            {
                xtype: 'panel',
                id: 'activitypub-account-credential-error',
                border: false,
                hidden: true,
                html: ''
            },
            {
                xtype: 'panel',
                id: 'activitypub-account-credential-summary',
                border: false,
                hidden: !linked,
                html: linked ? activitypub.panel.AccountCredential.buildSummaryHtml(summary) : ''
            },
            {
                xtype: 'checkbox',
                id: 'activitypub-account-credential-enabled',
                boxLabel: _('activitypub.credential.enabled'),
                description: esc(_('activitypub.credential.enabled_desc')),
                hidden: !linked,
                checked: summary.enabled === true,
                listeners: {
                    check: {
                        fn: function (field, checked) {
                            if (!this.rendered || this.syncing) {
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
                id: 'activitypub-account-credential-unlink',
                text: _('activitypub.credential.unlink'),
                hidden: !linked,
                style: {marginTop: '10px'},
                handler: function () {
                    this.unlink();
                },
                scope: this
            }
        ]
    });
    activitypub.panel.AccountCredential.superclass.constructor.call(this, config);

    this.summary = config.summary || {};
};
Ext.extend(activitypub.panel.AccountCredential, MODx.Panel, {
    esc: function (value) {
        return Ext.util.Format.htmlEncode(value === null || value === undefined ? '' : String(value));
    },

    renderSummary: function (summary) {
        this.summary = summary || {};
        var linked = this.summary.linked === true;
        var form = Ext.getCmp('activitypub-account-credential-form');
        var panel = Ext.getCmp('activitypub-account-credential-summary');
        var enabled = Ext.getCmp('activitypub-account-credential-enabled');
        var unlink = Ext.getCmp('activitypub-account-credential-unlink');

        if (form && form.rendered) {
            if (linked) {
                form.hide();
                var token = Ext.getCmp('activitypub-account-credential-token');
                if (token && token.rendered) {
                    token.setValue('');
                }
            } else {
                form.show();
            }
        }
        if (enabled && enabled.rendered) {
            this.syncing = true;
            enabled.setValue(this.summary.enabled === true);
            this.syncing = false;
            if (linked) {
                enabled.show();
            } else {
                enabled.hide();
            }
        }
        if (unlink && unlink.rendered) {
            if (linked) {
                unlink.show();
            } else {
                unlink.hide();
            }
        }
        if (panel && panel.rendered) {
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
        return activitypub.panel.AccountCredential.buildSummaryHtml(this.summary);
    },

    /**
     * The helper link under the instance field: once the typed value is a
     * public host, offer {instance}/settings/applications/new where the
     * application (and its access token) is created.
     */
    updateInstanceHelp: function () {
        var help = Ext.getCmp('activitypub-account-credential-instance-help');
        if (!help || !help.rendered) {
            return;
        }
        var field = Ext.getCmp('activitypub-account-credential-instance');
        var host = field ? activitypub.panel.AccountCredential.instanceHost(field.getValue()) : '';
        if (host === '') {
            help.update('');
            help.hide();
            return;
        }
        help.update(
            '<a href="https://' + this.esc(host) + '/settings/applications/new" target="_blank" rel="noopener">' +
                this.esc(_('activitypub.credential.instance_new_app')) +
            '</a>'
        );
        help.show();
    },

    link: function () {
        var instance = Ext.getCmp('activitypub-account-credential-instance');
        var token = Ext.getCmp('activitypub-account-credential-token');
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
        var panel = Ext.getCmp('activitypub-account-credential-error');
        if (!panel) {
            return;
        }
        panel.update(
            '<p style="padding: 8px 12px; border: 1px solid #d98b8b; background: #fdf0f0; color: #8a2b2b; margin-top: 10px;">' +
                this.esc(message) +
            '</p>'
        );
        panel.show();
    },

    clearError: function () {
        var panel = Ext.getCmp('activitypub-account-credential-error');
        if (panel) {
            panel.update('');
            panel.hide();
        }
    }
});

activitypub.panel.AccountCredential.instanceHost = function (value) {
    var raw = Ext.util.Format.trim(String(value === null || value === undefined ? '' : value));
    if (raw === '') {
        return '';
    }
    // same shape as the server's instance gate: a bare public HTTPS host
    raw = raw.replace(/^[a-z][a-z0-9+.\-]*:\/\//i, '');
    raw = raw.split(/[/?#]/)[0];
    raw = raw.replace(/^[^@]*@/, '').toLowerCase().replace(/\.+$/, '');
    if (!/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/.test(raw)) {
        return '';
    }
    return raw;
};

activitypub.panel.AccountCredential.buildSummaryHtml = function (summary) {
    summary = summary || {};
    var esc = function (value) {
        return Ext.util.Format.htmlEncode(value === null || value === undefined ? '' : String(value));
    };
    var handle = summary.handle || '';
    if (handle === '' && summary.acct && summary.instance) {
        handle = summary.acct.replace(/^@/, '') + '@' + summary.instance;
    }
    var html = '<div style="padding: 10px 12px; border: 1px solid #b6d4e8; background: #eef7fc;">';
    var avatar = String(summary.avatar || '');
    if (/^https:\/\//i.test(avatar)) {
        html += '<img src="' + esc(avatar) + '" alt="" style="float: left; width: 48px; height: 48px; margin-right: 12px;" />';
    }
    html += '<div style="font-weight: bold;">@' + esc(handle) + '</div>';
    if (summary.display_name) {
        html += '<div>' + esc(summary.display_name) + '</div>';
    }
    if (summary.verifiedon) {
        var verified = new Date(parseInt(summary.verifiedon, 10) * 1000);
        if (!isNaN(verified.getTime())) {
            html += '<div style="color: #666;">' + esc(_('activitypub.credential.verified')) + ': ' +
                esc(Ext.util.Format.date(verified, 'Y-m-d H:i')) + '</div>';
        }
    }
    if (summary.invalid) {
        html += '<div style="margin-top: 8px; padding: 6px 8px; border: 1px solid #d98b8b; background: #fdf0f0; color: #8a2b2b;">' +
            esc(_('activitypub.credential.invalid')) +
        '</div>';
    }
    html += '<div style="margin-top: 8px; color: #444;">' +
        esc(_('activitypub.credential.crosspost_help')) +
    '</div>';
    html += '</div>';

    return html;
};

Ext.reg('activitypub-account-credential', activitypub.panel.AccountCredential);
