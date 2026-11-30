import IntegrationEditView from 'views/admin/integrations/edit';
import Model from 'model';

export default class CallConnectorIntegrationSettingsView extends IntegrationEditView {
    templateContent = `
        <div class="button-container">
            <div class="btn-group">
                <button class="btn btn-primary btn-xs-wide" data-action="save">{{translate 'Save'}}</button>
                <button class="btn btn-default btn-xs-wide" data-action="cancel">{{translate 'Cancel'}}</button>
            </div>
        </div>
        <div class="row">
            <div class="col-sm-6">
                <div class="panel panel-default">
                    <div class="panel-body panel-body-form">
                        <div class="cell form-group" data-name="enabled">
                            <label class="control-label" data-name="enabled">{{translate 'enabled' scope='Integration' category='fields'}}</label>
                            <div class="field" data-name="enabled">{{{enabled}}}</div>
                        </div>
                        {{#each fieldDataList}}
                            <div class="cell form-group" data-name="{{name}}">
                                <label class="control-label" data-name="{{name}}">{{label}}</label>
                                <div class="field" data-name="{{name}}">{{{var name ../this}}}</div>
                            </div>
                        {{/each}}
                    </div>
                </div>
            </div>
            <div class="col-sm-6">
                <div class="well">
                    {{complexText helpText}}
                    <div class="call-connector-connection-help">{{{connectionHelp}}}</div>
                </div>
            </div>
        </div>
    `;

    setup() {
        this.addActionHandler('save', () => this.save());
        this.addActionHandler('cancel', () => this.actionCancel());
        this.integration = 'CallConnector';
        this.helpText = this.translate(this.integration, 'help', 'Integration');
        this.fieldList = [];
        this.fieldDataList = [];
        this.createView('connectionHelp', 'call-connector:views/connection-help', {
            selector: '.call-connector-connection-help',
        });
        this.model = new Model({}, {entityType: 'Integration', urlRoot: 'Integration'});
        this.model.id = this.integration;

        // Keep native form controls without registering an Integrations menu entry.
        const fields = this.getMetadata().get('app.callConnectorSettings.fields');
        this.model.setDefs({fields: {enabled: {required: true, type: 'bool'}, ...fields}});
        this.model.populateDefaults();
        Object.keys(fields).forEach(name => {
            this.fieldDataList.push({name, label: this.translate(name, 'fields', 'Integration')});
        });
        this.wait(this.model.fetch().then(() => {
            this.createFieldView('bool', 'enabled');
            Object.keys(fields).forEach(name => {
                this.createFieldView(fields[name].type, name, undefined, fields[name]);
            });
        }));
    }

    createFieldView(type, name, readOnly, params) {
        const tooltip = 'Integration.callConnector' + name[0].toUpperCase() + name.slice(1);
        super.createFieldView(type, name, readOnly, {...params, tooltip});
    }

    actionCancel() {
        if (this.options.standalone) {
            this.getRouter().navigate('#Admin', {trigger: true});
            return;
        }
        super.actionCancel();
    }

    // Keep settings editable while the integration is disabled.
    afterRender() {}
}
