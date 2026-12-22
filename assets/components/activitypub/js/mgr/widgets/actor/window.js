activitypub.window.Actor = function (config) {
    config = config || {};
    config.isUpdate = config.isUpdate === true;

    Ext.apply(config, {
        title: config.isUpdate ? _('activitypub.actor.update') : _('activitypub.actor.create'),
        url: activitypub.config.connectorUrl,
        baseParams: {
            action: config.isUpdate
                ? 'MatDave\\ActivityPub\\Processors\\Actor\\UpdateFromGrid'
                : 'MatDave\\ActivityPub\\Processors\\Actor\\Create'
        },
        record: config.record || {},
        modal: true,
        autoHeight: true,
        closeAction: 'close',
        width: 600,
        fields: this.getFields(config)
    });

    activitypub.window.Actor.superclass.constructor.call(this, config);
};

Ext.extend(activitypub.window.Actor, MODx.Window, {
    getFields: function (config) {
        var fields = [];

        if (!config.isUpdate) {
            fields.push({
                xtype: 'modx-combo-user',
                fieldLabel: _('activitypub.field.user'),
                name: 'user',
                anchor: '100%',
                allowBlank: false
            });
        }

        fields.push({
            xtype: 'activitypub-combo-actor_type',
            fieldLabel: _('activitypub.field.type'),
            name: 'type',
            anchor: '100%',
            allowBlank: false,
            editable: false,
            value: 'Person'
        }, {
            xtype: 'textfield',
            fieldLabel: _('activitypub.field.fullname'),
            name: 'fullname',
            anchor: '100%',
            maxLength: 100
        }, {
            xtype: 'textfield',
            fieldLabel: _('activitypub.field.profile'),
            name: 'profile',
            anchor: '100%',
            maxLength: 255
        }, {
            xtype: 'modx-combo-browser',
            fieldLabel: _('activitypub.field.icon'),
            name: 'icon',
            anchor: '100%',
            editable: true,
            maxLength: 255,
            source: MODx.config['photo_profile_source'] || MODx.config.default_media_source,
            listeners: {
                select: {
                    fn: function (data) {
                        this.setValue(data.fullRelativeUrl);
                    }
                }
            }
        }, {
            xtype: 'checkbox',
            fieldLabel: _('activitypub.field.manuallyApprovesFollowers'),
            name: 'manuallyApprovesFollowers',
            anchor: '100%',
            checked: config.isUpdate
                ? (
                    config.record.manuallyApprovesFollowers === true ||
                    config.record.manuallyApprovesFollowers === 1 ||
                    config.record.manuallyApprovesFollowers === '1'
                )
                : true
        });

        if (config.isUpdate) {
            fields.push({
                xtype: 'hidden',
                name: 'id'
            }, {
                xtype: 'hidden',
                name: 'data'
            });
        }

        return fields;
    },

    submit: function () {
        var form = this.fp.getForm();
        if (!form.isValid()) {
            return false;
        }

        if (this.config.isUpdate) {
            var data = form.getValues();
            data.id = this.config.record.id;
            delete data.data;
            form.findField('data').setValue(Ext.util.JSON.encode(data));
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

Ext.reg('activitypub-window-actor', activitypub.window.Actor);
