import View from 'view';

export default class CallConnectorAdminSettingsView extends View {
    templateContent = `
        <div class="page-header">
            <h3>
                <a href="#Admin">{{translate 'Administration' scope='Admin'}}</a>
                <span class="breadcrumb-separator"><span></span></span>
                {{translate 'Call Connector Settings' scope='Admin'}}
            </h3>
        </div>
        <div class="call-connector-settings">{{{content}}}</div>
    `;

    setup() {
        this.createView('content', 'call-connector:views/integration-settings', {
            selector: '.call-connector-settings',
            integration: 'CallConnector',
            standalone: true,
        });
    }

    updatePageTitle() {
        this.setPageTitle(this.translate('Call Connector Settings', 'labels', 'Admin'));
    }
}
