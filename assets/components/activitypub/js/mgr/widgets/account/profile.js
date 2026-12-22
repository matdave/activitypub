// The Profile tab of the My ActivityPub page: the owner's editable actor
// details. The server resolves the actor from the logged-in user and only
// accepts the five profile fields; username changes stay in the rename window.
activitypub.panel.AccountProfile = function (config) {
    config = config || {};
    var account = activitypub.config.account || {};
    var actor = config.actor || account.actor || {};
    this.actor = actor;

    var items = [
        {
            html: _('activitypub.account.tab_profile_desc'),
            cls: 'panel-desc'
        },
        {
            xtype: 'form',
            id: 'activitypub-account-profile-form',
            border: false,
            layout: 'form',
            cls: 'main-wrapper',
            items: [
                {
                    xtype: 'activitypub-combo-actor_type',
                    id: 'activitypub-account-profile-type',
                    fieldLabel: _('activitypub.field.type'),
                    allowBlank: false,
                    editable: false,
                    value: actor.type || 'Person',
                    anchor: '100%'
                },
                {
                    xtype: 'textfield',
                    id: 'activitypub-account-profile-fullname',
                    fieldLabel: _('activitypub.field.fullname'),
                    maxLength: 100,
                    value: actor.fullname || '',
                    anchor: '100%'
                },
                {
                    xtype: 'textfield',
                    id: 'activitypub-account-profile-profile',
                    fieldLabel: _('activitypub.field.profile'),
                    maxLength: 255,
                    value: actor.profile || '',
                    anchor: '100%'
                },
                {
                    xtype: 'modx-combo-browser',
                    id: 'activitypub-account-profile-icon',
                    fieldLabel: _('activitypub.field.icon'),
                    editable: true,
                    maxLength: 255,
                    value: actor.icon || '',
                    source: MODx.config['photo_profile_source'] || MODx.config.default_media_source,
                    anchor: '100%',
                    listeners: {
                        select: {
                            fn: function (data) {
                                this.setValue(data.fullRelativeUrl);
                            }
                        },scope:this
                    }
                },
                {
                    xtype: 'checkbox',
                    id: 'activitypub-account-profile-manually-approves-followers',
                    boxLabel: _('activitypub.field.manuallyApprovesFollowers'),
                    checked: actor.manuallyApprovesFollowers === true
                        || actor.manuallyApprovesFollowers === 1
                        || actor.manuallyApprovesFollowers === '1',
                    anchor: '100%'
                },
                {
                    xtype: 'button',
                    cls: 'primary-button',
                    text: _('activitypub.account.profile_save'),
                    handler: this.save,
                    scope: this
                }
            ]
        }
    ];

    if (!actor.deleted) {
        items.push({
            layout: 'form',
            cls: 'main-wrapper',
            style: {
                paddingTop: '0'
            },
            items: [
                {
                    xtype: 'button',
                    text: _('activitypub.actor.rename'),
                    handler: function () {
                        activitypub.renameActor(
                            {id: actor.id, username: actor.username},
                            null,
                            function () {
                                location.reload();
                            }
                        );
                    }
                }
            ]
        });
    }

    Ext.apply(config, {
        border: false,
        id: 'activitypub-account-profile',
        items: items
    });
    activitypub.panel.AccountProfile.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.panel.AccountProfile, MODx.Panel, {
    save: function () {
        var type = Ext.getCmp('activitypub-account-profile-type');
        var fullname = Ext.getCmp('activitypub-account-profile-fullname');
        var profile = Ext.getCmp('activitypub-account-profile-profile');
        var icon = Ext.getCmp('activitypub-account-profile-icon');
        var manual = Ext.getCmp('activitypub-account-profile-manually-approves-followers');

        var params = {
            action: 'MatDave\\ActivityPub\\Processors\\Account\\UpdateActor',
            type: type ? (type.getValue() || 'Person') : 'Person',
            fullname: fullname ? String(fullname.getValue() || '') : '',
            profile: profile ? String(profile.getValue() || '') : '',
            icon: icon ? String(icon.getValue() || '') : '',
            manuallyApprovesFollowers: manual && manual.getValue() === true ? 1 : 0
        };

        MODx.Ajax.request({
            url: activitypub.config.connectorUrl,
            params: params,
            listeners: {
                success: {
                    fn: function (response) {
                        var object = (response && response.object) || {};
                        var account = activitypub.config.account || {};
                        var current = Ext.apply({}, account.actor || {}, object);
                        this.actor = current;
                        activitypub.account.updateActorState(current);
                        MODx.msg.status({
                            title: _('activitypub.account.tab_profile'),
                            message: (response && response.message) || _('activitypub.account.profile_saved'),
                            delay: 3
                        });
                    },
                    scope: this
                },
                failure: {
                    fn: function (response) {
                        MODx.msg.alert(
                            _('activitypub.account.tab_profile'),
                            (response || {}).message || _('activitypub.actor_err_save')
                        );
                    },
                    scope: this
                }
            }
        });
    }
});
Ext.reg('activitypub-account-profile', activitypub.panel.AccountProfile);
