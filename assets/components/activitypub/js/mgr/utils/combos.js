activitypub.combo.User = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        name: 'user',
        hiddenName: 'user',
        fields: ['id', 'username', 'fullname'],
        displayField: 'username',
        valueField: 'id',
        mode: 'remote',
        triggerAction: 'all',
        queryParam: 'query',
        minChars: 1,
        typeAhead: true,
        editable: true,
        selectOnFocus: false,
        preventRender: true,
        forceSelection: true,
        enableKeyEvents: true,
        url: activitypub.config.connectorUrl,
        pageSize: 20,
        loadingText: _('loading'),
        emptyText: _('activitypub.combo.empty.directive'),
        baseParams: {
            action: 'MatDave\\ActivityPub\\Processors\\User\\GetList'
        }
    });
    activitypub.combo.User.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.combo.User, MODx.combo.ComboBox);
Ext.reg('activitypub-combo-user', activitypub.combo.User);

activitypub.combo.Actor = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        fields: ['id', 'username', 'fullname'],
        displayField: 'username',
        valueField: 'id',
        mode: 'remote',
        triggerAction: 'all',
        queryParam: 'query',
        minChars: 0,
        editable: false,
        selectOnFocus: false,
        preventRender: true,
        forceSelection: true,
        enableKeyEvents: true,
        url: activitypub.config.connectorUrl,
        pageSize: 0,
        loadingText: _('loading'),
        emptyText: _('activitypub.combo.empty.directive'),
        baseParams: {
            action: 'MatDave\\ActivityPub\\Processors\\Actor\\GetList',
            sort: 'username',
            dir: 'asc',
            limit: 0
        }
    });
    activitypub.combo.Actor.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.combo.Actor, MODx.combo.ComboBox);
Ext.reg('activitypub-combo-actor', activitypub.combo.Actor);

activitypub.combo.ActorType = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        fields: ['value'],
        displayField: "value",
        valueField: "value",
        mode: "remote",
        triggerAction: "all",
        emptyText: _("activitypub.combo.empty.directive"),
        editable: true,
        selectOnFocus: false,
        preventRender: true,
        forceSelection: true,
        enableKeyEvents: true,
        url: activitypub.config.connectorUrl,
        pageSize: 10,
        baseParams: {
            action: "MatDave\\ActivityPub\\Processors\\Combo\\ActorType",
        }
    });
    activitypub.combo.ActorType.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.combo.ActorType, MODx.combo.ComboBox);
Ext.reg("activitypub-combo-actor_type", activitypub.combo.ActorType);

activitypub.combo.ActivityType = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        fields: ['value'],
        displayField: "value",
        valueField: "value",
        mode: "remote",
        triggerAction: "all",
        emptyText: _("activitypub.combo.empty.directive"),
        editable: true,
        selectOnFocus: false,
        preventRender: true,
        forceSelection: true,
        enableKeyEvents: true,
        url: activitypub.config.connectorUrl,
        pageSize: 10,
        baseParams: {
            action: "MatDave\\ActivityPub\\Processors\\Combo\\ActivityType",
        }
    });
    activitypub.combo.ActivityType.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.combo.ActivityType, MODx.combo.ComboBox);
Ext.reg("activitypub-combo-activity_type", activitypub.combo.ActivityType);

activitypub.combo.ObjectType = function (config) {
    config = config || {};
    Ext.applyIf(config, {
        fields: ['value'],
        displayField: "value",
        valueField: "value",
        mode: "remote",
        triggerAction: "all",
        emptyText: _("activitypub.combo.empty.directive"),
        editable: true,
        selectOnFocus: false,
        preventRender: true,
        forceSelection: true,
        enableKeyEvents: true,
        url: activitypub.config.connectorUrl,
        pageSize: 10,
        baseParams: {
            action: "MatDave\\ActivityPub\\Processors\\Combo\\ObjectType",
        }
    });
    activitypub.combo.ObjectType.superclass.constructor.call(this, config);
};
Ext.extend(activitypub.combo.ObjectType, MODx.combo.ComboBox);
Ext.reg("activitypub-combo-object_type", activitypub.combo.ObjectType);