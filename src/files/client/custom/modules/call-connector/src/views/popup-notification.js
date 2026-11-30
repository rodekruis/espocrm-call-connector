import PopupNotificationView from 'views/popup-notification';
import RecordModalHelper from 'helpers/record-modal';

export default class CallConnectorPopupNotificationView extends PopupNotificationView {
    template = 'call-connector:popup-notification';
    type = 'callConnector';

    setup() {
        this.call = null;
        this.popup = null;
        this.failed = false;
        this.stale = false;
        this.dismissing = false;
        this.dismissed = false;
        this.saved = false;
        this.busy = false;
        this.matches = [];
        this.accounts = [];
        this.eventId = this.notificationId || this.notificationData.eventId;

        this.on('update-data', data => {
            if (!this.saved && data.state && data.state !== 'pending') {
                super.resolveCancel();
            }
        });
        this.once('remove', () => clearInterval(this.refreshTimer));

        if (!this.eventId) {
            this.failed = true;
            return;
        }

        this.wait(
            Espo.Ajax.getRequest('CallConnector/popup/' + encodeURIComponent(this.eventId))
                .then(popup => {
                    this.popup = popup;
                    if (popup.state !== 'pending' || !popup.visible) {
                        this.stale = true;
                        return null;
                    }

                    const records = popup.matches.map(record =>
                        Espo.Ajax.getRequest(record.entityType + '/' + encodeURIComponent(record.id))
                            .then(person => ({...record, name: person.name || this.label('popupUnnamed')}))
                    );
                    const accounts = popup.accounts.map(id =>
                        Espo.Ajax.getRequest('Account/' + encodeURIComponent(id))
                            .then(account => ({id, name: account.name || this.label('popupUnnamed')}))
                    );
                    return Promise.all([
                        Espo.Ajax.getRequest('Call/' + encodeURIComponent(popup.callId)),
                        Promise.all(records),
                        Promise.all(accounts),
                    ]);
                })
                .then(result => {
                    if (result) {
                        [this.call, this.matches, this.accounts] = result;
                    }
                })
                .catch(error => {
                    this.failed = true;
                    console.error('Unable to load call notification.', error);
                })
        );

        this.on('after:render', () => {
            this.$el.find('[data-connector-action="link"]').on('click', event => {
                const button = event.currentTarget;
                this.link(button.dataset.entityType, button.dataset.id);
            });
            this.$el.find('[data-connector-action="create-contact"]').on('click', () => this.createRecord('Contact'));
            this.$el.find('[data-connector-action="create-account"]').on('click', () => this.createRecord('Account'));
            this.$el.find('[data-connector-action="save"]').on('click', () => this.saveNote());
            this.$el.find('[data-connector-action="view-call"]').on('click', () =>
                this.$el.find('.call-connector-panel').prop('open', false)
            );
        });
    }

    label(key) {
        return this.translate('callConnector' + key[0].toUpperCase() + key.slice(1), 'labels', 'Global');
    }

    data() {
        const label = key => this.label(key);
        const call = this.call;
        const popup = this.popup || {};
        const showMatching = popup.matchingAvailable && !call?.callConnectorWithheld && !!call?.callConnectorCallerNumber;

        return {
            ...super.data(),
            title: label('popupTitle'),
            saved: this.saved,
            savedMessage: label('popupSaved'),
            callUrl: call?.id ? '#Call/view/' + encodeURIComponent(call.id) : '',
            viewCall: label('popupViewCall'),
            status: label(this.notificationData.eventType === 'ringing' ? 'popupRinging' : 'popupAnswered'),
            number: call?.callConnectorWithheld ?
                label('popupWithheld') :
                call?.callConnectorCallerNumber || label('popupNumberUnavailable'),
            numberLabel: label('popupNumber'),
            detailsUnavailable: this.failed ? label('popupDetailsUnavailable') : '',
            note: label('popupNote'),
            saveNote: label('popupSaveNote'),
            close: label('popupClose'),
            fold: label('popupFold'),
            unfold: label('popupUnfold'),
            contactLabel: label('popupContact'),
            accountLabel: label('popupAccount'),
            noAccount: label('popupNoAccount'),
            noMatches: label('popupNoMatches'),
            unavailableMatches: Math.max(0, (popup.matchCount || 0) - this.matches.length),
            unavailableLabel: label('popupMatchesUnavailable'),
            recentLabel: label('popupRecentCalls'),
            callsLast24h: popup.callsLast24h,
            canSeeRecent: popup.canSeeRecent,
            matchingAvailable: showMatching,
            matches: this.matches.map(record => ({
                ...record,
                typeLabel: label(record.entityType === 'Contact' ? 'popupContact' : 'popupLead'),
                url: '#' + record.entityType + '/view/' + encodeURIComponent(record.id),
                canLink: !(call?.parentType === record.entityType && call?.parentId === record.id) &&
                    (record.entityType === 'Contact' ? popup.canLinkContact : popup.canLinkLead),
            })),
            accounts: this.accounts.map(account => ({
                ...account,
                url: '#Account/view/' + encodeURIComponent(account.id),
            })),
            link: label('popupLink'),
            create: label('popupCreateContact'),
            createAccount: label('popupCreateAccount'),
            cancel: this.translate('Cancel'),
            canCreate: showMatching && popup.canCreateContact && popup.matchCount === 0,
            canCreateAccount: showMatching && popup.canCreateAccount && this.accounts.length === 0,
            noAccountAvailable: this.accounts.length === 0 && !popup.canCreateAccount,
            canSaveNote: popup.canSaveNote,
        };
    }

    setBusy(busy) {
        this.busy = busy;
        this.$el.find('button').prop('disabled', busy);
    }

    postAction(action, body) {
        if (this.busy) return Promise.resolve(false);
        this.setBusy(true);
        return Espo.Ajax.postRequest(
            'CallConnector/popup/' + encodeURIComponent(this.eventId) + '/' + action, body
        ).then(() => {
            if (action === 'discard') {
                super.resolveCancel();
            } else {
                Espo.Ui.success(this.label('popupActionSaved'));
            }
            return true;
        }).catch(error => {
            console.error('Unable to complete call action.', error);
            Espo.Ui.error(this.label('popupActionFailed'));
            return false;
        }).finally(() => this.setBusy(false));
    }

    link(entityType, id) {
        return this.postAction('link', {entityType, id});
    }

    createRecord(entityType) {
        if (this.busy) return;
        new RecordModalHelper().showCreate(this, {
            entityType,
            attributes: {phoneNumber: '+' + this.call.callConnectorCallerNormalized},
            afterSave: model => {
                const button = this.$el.find('[data-connector-action="create-' + entityType.toLowerCase() + '"]');
                const link = () => this.link(entityType, model.id).then(linked => {
                    if (!linked) return;
                    button.remove();
                    const name = model.get('name') || model.get('lastName') || this.label('popupUnnamed');
                    const recordLink = $('<a>').attr(
                        'href', '#' + entityType + '/view/' + encodeURIComponent(model.id)
                    ).attr('title', name).text(name);
                    if (entityType === 'Contact') {
                        this.$el.find('.call-connector-panel__no-matches').empty().append(recordLink);
                    } else {
                        this.$el.find('.call-connector-panel__account-value').append(recordLink);
                    }
                });
                button.text(this.label('popupRetryLink')).off('click').on('click', link);
                link();
            },
        }).catch(error => {
            console.error('Unable to open record form.', error);
            Espo.Ui.error(this.label('popupActionFailed'));
        });
    }

    async saveNote() {
        if (this.busy) return;
        const note = this.$el.find('.call-connector-panel__note').val().trim();

        this.setBusy(true);
        try {
            if (note) {
                const url = 'Call/' + encodeURIComponent(this.call.id);
                const latest = await Espo.Ajax.getRequest(url);
                if (!Object.prototype.hasOwnProperty.call(latest, 'description')) {
                    throw new Error('Call description is not readable.');
                }
                const description = latest.description ? latest.description + '\n\n' + note : note;
                const options = {};
                if (latest.versionNumber != null) {
                    options.headers = {'X-Version-Number': String(latest.versionNumber)};
                }
                await Espo.Ajax.putRequest(url, {description}, options);
            }
        } catch (error) {
            console.error('Unable to save call note.', error);
            Espo.Ui.error(this.label('popupNoteFailed'));
            this.setBusy(false);
            return;
        }

        this.saved = true;
        clearInterval(this.refreshTimer);
        try {
            await Espo.Ajax.postRequest('CallConnector/popup/' + encodeURIComponent(this.eventId) + '/dismiss');
            this.dismissed = true;
        } catch (error) {
            console.error('Unable to dismiss call notification.', error);
            Espo.Ui.error(this.label('popupDismissFailed'));
        }
        this.setBusy(false);
        this.render();
    }

    onShow() {
        if (this.stale) {
            super.resolveCancel();
            return;
        }

        if (this.popup?.sound) {
            this.playSound();
        }

        if (this.popup?.autoOpen && this.popup.eventType === 'answered' && this.call?.id) {
            this.getRouter().navigate('#Call/view/' + encodeURIComponent(this.call.id), {trigger: true});
        }

        if (!this.eventId || this.failed) {
            return;
        }

        const interval = this.getConfig().get('popupNotificationsCheckInterval') || 15;
        this.refreshTimer = setInterval(() => {
            Espo.Ajax.getRequest('CallConnector/popup/' + encodeURIComponent(this.eventId))
                .then(popup => {
                    if (popup.state !== 'pending' || !popup.visible) {
                        super.resolveCancel();
                    }
                })
                .catch(error => {
                    clearInterval(this.refreshTimer);
                    console.error('Unable to refresh call notification.', error);
                    Espo.Ui.error(this.label('popupRefreshFailed'));
                });
        }, interval * 1000);
    }

    resolveCancel() {
        if (!this.eventId || this.dismissed) {
            super.resolveCancel();
            return;
        }

        if (this.dismissing || this.busy) {
            return;
        }

        this.dismissing = true;
        Espo.Ajax.postRequest('CallConnector/popup/' + encodeURIComponent(this.eventId) + '/dismiss')
            .then(() => super.resolveCancel())
            .catch(error => {
                this.dismissing = false;
                console.error('Unable to dismiss call notification.', error);
                Espo.Ui.error(this.label('popupDismissFailed'));
            });
    }
}
