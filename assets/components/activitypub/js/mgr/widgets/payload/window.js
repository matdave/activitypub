// The read-only "View payload" viewer of the manager grids (Inbound,
// ActivityStream, Remote tabs). One window, configured with the row and
// the connector action that serves its payload:
//
//   Inbound\GetPayload  — the raw stored payload as received
//   Activity\GetPayload — the built activity document, as served now
//   Outbound\GetPayload — the exact stored delivery bytes
//
// The window fetches the payload on show and renders it as encoded text
// inside a <pre> — remote content is never interpreted as HTML. There is
// no form to submit: the Save button of MODx.Window is replaced by a
// Copy button and the submit is a no-op.

activitypub.window.Payload = function (config) {
    config = config || {};

    Ext.apply(config, {
        title: config.title || _('activitypub.payload.title'),
        url: activitypub.config.connectorUrl,
        baseParams: {
            action: config.action || ''
        },
        record: config.record || {},
        modal: true,
        autoScroll: true,
        autoHeight: true,
        closeAction: 'close',
        allowDrop: false,
        width: 600,
        buttons: this.getButtons(config),
        fields: this.getFields(config)
    });

    // the plain text last rendered into the <pre>, the Copy button's source
    this.payloadRaw = '';

    activitypub.window.Payload.superclass.constructor.call(this, config);

    this.on('show', this.loadPayload, this);
};

Ext.extend(activitypub.window.Payload, MODx.Window, {
    getFields: function (config) {
        var note = config.note || '';
        return [
            {
                xtype: 'displayfield',
                name: 'activitypub_payload_meta',
                value: '<span style="color: #666;">' + Ext.util.Format.htmlEncode(_('activitypub.payload.loading')) + '</span>'
            },
            {
                xtype: 'displayfield',
                name: 'activitypub_payload_note',
                value: note
                    ? '<span style="color: #666; font-style: italic;">' + Ext.util.Format.htmlEncode(note) + '</span>'
                    : ''
            },
            {
                xtype: 'displayfield',
                name: 'activitypub_payload_body',
                value: ''
            }
        ];
    },

    getButtons: function () {
        return [
            {
                text: _('activitypub.payload.copy'),
                scope: this,
                handler: this.copyPayload
            },
            {
                text: _('close'),
                scope: this,
                handler: function () {
                    this.close();
                }
            }
        ];
    },

    // read-only window: nothing to submit, the ENTER key must not POST
    submit: function () {
        return false;
    },

    loadPayload: function () {
        MODx.Ajax.request({
            url: this.config.url,
            // config.params: extra request parameters (own=1 on My ActivityPub)
            params: Ext.apply({}, this.config.params || {}, {
                action: this.config.baseParams.action,
                id: (this.config.record || {}).id
            }),
            listeners: {
                success: {
                    fn: function (r) {
                        this.renderPayload((r || {}).object || {});
                    },
                    scope: this
                },
                failure: {
                    fn: function (r) {
                        this.renderError((r || {}).message || _('activitypub.payload.err'));
                    },
                    scope: this
                }
            }
        });
    },

    // metaFields: [{name, lexicon}] pairs rendered from the response row,
    // every value html-encoded
    renderPayload: function (o) {
        var meta = [];
        var fields = this.config.metaFields || [];
        for (var i = 0; i < fields.length; i++) {
            var name = fields[i].name;
            var value = o[name];
            if (value === undefined || value === null || value === '') {
                continue;
            }
            meta.push(
                '<strong>' + Ext.util.Format.htmlEncode(_(fields[i].lexicon)) + ':</strong> ' +
                Ext.util.Format.htmlEncode(String(value))
            );
        }
        var metaField = this.fp.getForm().findField('activitypub_payload_meta');
        if (metaField) {
            metaField.setValue(meta.join(' &nbsp;&middot;&nbsp; '));
        }

        // the Activity tab serves the built document as `payload`, the
        // stored bytes arrive as payload_json (decoded) plus payload_raw;
        // a decode failure falls back to the raw text, with a flag
        var json = (o.payload !== undefined) ? o.payload : (o.payload_json !== undefined ? o.payload_json : null);
        var valid = o.payload_valid !== undefined ? o.payload_valid : (json !== null && json !== undefined);
        var text = json !== null && json !== undefined
            ? JSON.stringify(json, null, 2)
            : (o.payload_raw !== undefined && o.payload_raw !== null ? String(o.payload_raw) : '');

        this.payloadRaw = text;
        var body = this.fp.getForm().findField('activitypub_payload_body');
        if (body) {
            var pre = '<pre style="max-height: 320px; overflow: auto; margin: 0; padding: 6px; ' +
                'background: #f5f5f5; border: 1px solid #ddd; font-family: Menlo, Consolas, monospace; ' +
                'font-size: 11px; white-space: pre-wrap; word-break: break-word;">';
            if (!valid) {
                pre += '<span style="color: #7a5c00;">' + Ext.util.Format.htmlEncode(_('activitypub.payload.not_json')) + '</span>\n';
            }
            pre += Ext.util.Format.htmlEncode(text) + '</pre>';
            body.setValue(pre);
        }
    },

    // a failed fetch shows the message, never blank
    renderError: function (message) {
        var body = this.fp.getForm().findField('activitypub_payload_body');
        if (body) {
            body.setValue(
                '<pre style="max-height: 320px; overflow: auto; margin: 0; padding: 6px; ' +
                'color: #a00; font-family: Menlo, Consolas, monospace; font-size: 11px; ' +
                'white-space: pre-wrap;">' + Ext.util.Format.htmlEncode(message) + '</pre>'
            );
        }
    },

    copyPayload: function () {
        var win = this;
        var text = this.payloadRaw || '';
        var done = function () {
            win.flashCopyButton();
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, function () {});
            return;
        }
        var ta = document.createElement('textarea');
        ta.value = text;
        document.body.appendChild(ta);
        ta.select();
        try {
            document.execCommand('copy');
            done();
        } catch (e) {}
        document.body.removeChild(ta);
    },

    flashCopyButton: function () {
        var fbar = this.fbar;
        if (!fbar || !fbar.items) {
            return;
        }
        var btn = fbar.items.get(0);
        if (btn && btn.setText) {
            btn.setText(_('activitypub.payload.copied'));
            Ext.defer(function () {
                // the window may be closed in the meantime
                if (!btn.isDestroyed) {
                    btn.setText(_('activitypub.payload.copy'));
                }
            }, 1500, this);
        }
    }
});

Ext.reg('activitypub-window-payload', activitypub.window.Payload);
