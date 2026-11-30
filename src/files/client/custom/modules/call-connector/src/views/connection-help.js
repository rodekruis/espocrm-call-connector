import View from 'view';

export default class CallConnectorConnectionHelpView extends View {
    templateContent = `
                <h4>{{translate 'Call center connection' scope='Admin'}}</h4>
                <p>{{translate 'callConnectorEndpointHelp' category='messages' scope='Admin'}}</p>
                <pre class="call-connector-endpoint">POST {{endpoint}}</pre>
                <p>{{translate 'callConnectorAuthenticationHelp' category='messages' scope='Admin'}}</p>
                <pre>Content-Type: application/json
X-Call-Connector-Key: &lt;CallConnectorAccessKey&gt;</pre>
                <p>{{translate 'callConnectorBodyKeyHelp' category='messages' scope='Admin'}}</p>
                <section>
                    <h4>{{translate 'JSON template and fields' scope='Admin'}}</h4>
                    <p>{{translate 'callConnectorTemplateHelp' category='messages' scope='Admin'}}</p>
                    <pre class="call-connector-json-template">{{jsonTemplate}}</pre>
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead><tr>
                                <th>{{translate 'Field' scope='Admin'}}</th>
                                <th>{{translate 'Requirement and purpose' scope='Admin'}}</th>
                            </tr></thead>
                            <tbody>{{#each fields}}<tr><td><code>{{name}}</code></td><td>{{description}}</td></tr>{{/each}}</tbody>
                        </table>
                    </div>
                </section>
                <section>
                    <h4>{{translate 'Example answered call' scope='Admin'}}</h4>
                    <p>{{translate 'callConnectorExampleHelp' category='messages' scope='Admin'}}</p>
                    <pre class="call-connector-example">{{example}}</pre>
                </section>
    `;

    data() {
        const names = ['event', 'externalCallId', 'espoCallId', 'callerNumber', 'agentLoginId',
            'agentExtension', 'source', 'dialedNumber', 'occurredAt', 'simulated', 'data', 'accessKey'];
        return {
            endpoint: this.getConfig().get('siteUrl').replace(/\/+$/, '') + '/api/v1/CallConnector/event',
            jsonTemplate: JSON.stringify({
                event: '<incoming|ringing|answered|ended>',
                externalCallId: '<unique-call-id>',
                espoCallId: '<existing-espo-call-id>',
                callerNumber: '<caller-number-or-anonymous>',
                agentLoginId: '<mapped-agent-login>',
                agentExtension: '<mapped-agent-extension>',
                source: '<phone-system-name>',
                dialedNumber: '<hotline-number>',
                occurredAt: '<ISO-8601-timestamp-with-timezone>',
                simulated: true,
                data: {'<custom-key>': '<string-value>'},
            }, null, 2),
            example: JSON.stringify({
                event: 'answered',
                externalCallId: 'test-call-001',
                callerNumber: '+96171123456',
                agentLoginId: 'operator1',
                simulated: true,
            }, null, 2),
            fields: names.map(name => ({
                name,
                description: this.translate('callConnectorField_' + name, 'messages', 'Admin'),
            })),
        };
    }

}
