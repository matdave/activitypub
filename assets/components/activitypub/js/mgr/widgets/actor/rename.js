// Rename an actor's username. Both pages reuse this window: the admin actor
// grid (activitypub_actor_edit) and the My ActivityPub header (the owner's
// own actor, activitypub_account). The confirmation spells out what a rename
// does and does not do; the processor is the only writer.
activitypub.window.ActorRename = function (config) {
    config = config || {};
    var record = config.record || {};

    Ext.apply(config, {
        title: _('activitypub.actor.rename'),
        url: activitypub.config.connectorUrl,
        baseParams: {
            action: 'MatDave\\ActivityPub\\Processors\\Actor\\Rename'
        },
        modal: true,
        autoHeight: true,
        closeAction: 'close',
        width: 560,
        fields: [{
            xtype: 'hidden',
            name: 'id'
        }, {
            xtype: 'displayfield',
            fieldLabel: _('username'),
            value: record.username || ''
        }, {
            xtype: 'textfield',
            fieldLabel: _('activitypub.actor.rename_username'),
            name: 'username',
            anchor: '100%',
            allowBlank: false,
            maxLength: 90,
            regex: /^[a-z0-9-]+$/,
            regexText: _('activitypub.actor_rename_err_invalid_username', {max: 90})
        }, {
            xtype: 'panel',
            border: false,
            hideLabel: true,
            html: '<p style="color: #6a1b1b; background: #fdecea; border: 1px solid #e0b4b4; padding: 8px;">' +
                Ext.util.Format.htmlEncode(_('activitypub.actor.rename_confirm', {
                    name: record.username || ''
                })) +
                '</p>'
        }]
    });

    activitypub.window.ActorRename.superclass.constructor.call(this, config);
};

Ext.extend(activitypub.window.ActorRename, MODx.Window, {
    submit: function () {
        var form = this.fp.getForm();
        if (!form.isValid()) {
            return false;
        }

        form.submit({
            waitMsg: this.config.waitMsg || _('saving'),
            scope: this,
            failure: function (frm, response) {
                this.fireEvent('failure', {f: frm, a: response});
                MODx.form.Handler.errorExt(response.result, frm);
                this.doLayout();
            },
            success: function (frm, response) {
                if (!response.result || !response.result.success) {
                    this.fireEvent('failure', {f: frm, a: response});
                    MODx.form.Handler.errorExt(response.result, frm);
                    return;
                }
                this.fireEvent('success', {f: frm, a: response});
                this.close();
                this.doLayout();
            }
        });

        return true;
    }
});

Ext.reg('activitypub-window-actor-rename', activitypub.window.ActorRename);

/**
 * Open the rename window for a record and refresh $scope on success.
 */
activitypub.renameActor = function (record, scope, onSuccess) {
    if (!record || !record.id) {
        return false;
    }
    var win = MODx.load({
        xtype: 'activitypub-window-actor-rename',
        record: record,
        listeners: {
            success: {
                fn: function () {
                    if (typeof onSuccess === 'function') {
                        onSuccess.call(scope || this);
                    } else if (scope && typeof scope.refresh === 'function') {
                        scope.refresh();
                    } else {
                        location.reload();
                    }
                },
                scope: scope || this
            }
        }
    });
    win.show();
    return true;
};
