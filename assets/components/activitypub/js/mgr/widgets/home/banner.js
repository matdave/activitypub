// The standing delivery-queue banner of the manager page. A cron worker that
// is not running (or cannot claim) leaves pending rows behind and delivery
// degrades silently, so the banner names the problem and the exact cron line.
//
// Checked once on render, i.e. on every manager page load. No polling: a
// configuration error does not need live updates, a refresh re-checks it.
activitypub.panel.QueueBanner = function (config) {
    config = config || {};
    Ext.apply(config, {
        border: false,
        hidden: true,
        bodyStyle: 'padding: 10px 12px; border: 1px solid #e0b252; background: #fff8e1; color: #8a6d3b;',
        html: ''
    });
    activitypub.panel.QueueBanner.superclass.constructor.call(this, config);
    this.on('afterrender', this.check, this);
};

Ext.extend(activitypub.panel.QueueBanner, MODx.Panel, {
    check: function () {
        MODx.Ajax.request({
            url: activitypub.config.connectorUrl,
            params: {
                action: 'MatDave\\ActivityPub\\Processors\\Queue\\GetStatus'
            },
            listeners: {
                success: {
                    fn: function (response) {
                        this.renderStatus((response || {}).object || {});
                    },
                    scope: this
                }
            }
        });
    },

    // queue:false means the table is not installed yet (pre-upgrade): stay
    // silent. Only a live stale row raises the banner; dead rows never do.
    renderStatus: function (status) {
        if (!status.queue || !status.stale) {
            this.hide();
            return;
        }

        var count = Math.max(0, parseInt(status.pending, 10) || 0);
        var message = _(
            count === 1
                ? 'activitypub.queue.banner_message_one'
                : 'activitypub.queue.banner_message'
        );
        var cron = Ext.util.Format.htmlEncode(String(status.cron || ''));

        this.update(
            '<div style="font-weight: bold;">' +
                Ext.util.Format.htmlEncode(_('activitypub.queue.banner_title')) +
            '</div>' +
            '<div style="margin-top: 4px;">' +
                Ext.util.Format.htmlEncode(message).replace('[[+count]]', count) +
            '</div>' +
            '<div style="margin-top: 4px;">' +
                '<strong>' + Ext.util.Format.htmlEncode(_('activitypub.queue.banner_cron')) + ':</strong> ' +
                '<code>' + cron + '</code>' +
            '</div>'
        );
        this.show();
    }
});
Ext.reg('activitypub-queue-banner', activitypub.panel.QueueBanner);
