<details class="call-connector-panel" aria-label="{{title}}" open>
    <summary class="call-connector-panel__fold">
        <span class="call-connector-panel__fold-label"><span aria-hidden="true">›</span><span class="call-connector-panel__visually-hidden">{{fold}}</span></span>
        <span class="call-connector-panel__unfold-label"><span aria-hidden="true">‹</span> <span>{{unfold}}</span></span>
    </summary>
    <header class="call-connector-panel__header">
        <div>
            <p class="call-connector-panel__eyebrow">{{status}}</p>
            <h4>{{title}}</h4>
        </div>
        <button type="button" class="call-connector-panel__close" data-action="close" aria-label="{{close}}">×</button>
    </header>
    <div class="call-connector-panel__body">
      {{#if saved}}
        <p role="status">{{savedMessage}}</p>
        {{#if callUrl}}<a href="{{callUrl}}">{{viewCall}}</a>{{/if}}
        <div class="call-connector-panel__actions">
            <button type="button" data-action="close">{{close}}</button>
        </div>
      {{else}}
        {{#if detailsUnavailable}}
            <p class="call-connector-panel__notice" role="status">{{detailsUnavailable}}</p>
        {{else}}
            <div class="call-connector-panel__phone">
                <p class="call-connector-panel__number"><span>{{numberLabel}}:</span> {{number}}</p>
                {{#if callUrl}}<a href="{{callUrl}}" data-connector-action="view-call">{{viewCall}}</a>{{/if}}
            </div>
            {{#if matchingAvailable}}
                {{#if canSeeRecent}}<p class="call-connector-panel__notice">{{recentLabel}}: {{callsLast24h}}</p>{{/if}}
                {{#each matches}}
                    <div class="call-connector-panel__row">
                        <span class="call-connector-panel__field-name">{{typeLabel}}:</span> <a href="{{url}}" title="{{name}}">{{name}}</a>
                        {{#if canLink}}
                            <button type="button" data-connector-action="link" data-entity-type="{{entityType}}" data-id="{{id}}">{{../link}}</button>
                        {{/if}}
                    </div>
                {{else}}
                    {{#unless unavailableMatches}}
                        <div class="call-connector-panel__row"><span class="call-connector-panel__field-name">{{contactLabel}}:</span> <span class="call-connector-panel__no-matches">{{noMatches}}</span>
                        {{#if canCreate}}<button type="button" class="call-connector-panel__text-action" data-connector-action="create-contact">{{create}}</button>{{/if}}</div>
                    {{/unless}}
                {{/each}}
                {{#if unavailableMatches}}
                    <p class="call-connector-panel__notice">{{unavailableMatches}} {{unavailableLabel}}</p>
                {{/if}}
                <div class="call-connector-panel__row">
                    <span class="call-connector-panel__field-name">{{accountLabel}}:</span>
                    <span class="call-connector-panel__account-value">{{#each accounts}}<a href="{{url}}" title="{{name}}">{{name}}</a>{{/each}}</span>
                    {{#if canCreateAccount}}<button type="button" class="call-connector-panel__text-action" data-connector-action="create-account">{{createAccount}}</button>{{/if}}
                    {{#if noAccountAvailable}}<span>{{noAccount}}</span>{{/if}}
                </div>
            {{/if}}
        {{/if}}
        {{#if canSaveNote}}
            <label class="call-connector-panel__label" for="call-connector-note-{{notificationId}}">{{note}}</label>
            <textarea id="call-connector-note-{{notificationId}}" class="call-connector-panel__note" rows="2"></textarea>
        {{/if}}
        <div class="call-connector-panel__actions">
            {{#if canSaveNote}}<button type="button" data-connector-action="save">{{saveNote}}</button>{{/if}}
            <button type="button" data-action="close">{{cancel}}</button>
        </div>
      {{/if}}
    </div>
</details>
