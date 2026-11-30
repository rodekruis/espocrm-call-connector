import VarcharFieldView from 'views/fields/varchar';

export default class AgentMappingFieldView extends VarcharFieldView {
    setup() {
        super.setup();
        if (!this.getUser().isAdmin()) {
            this.wait(this.setReadOnly(true));
        }
    }
}
