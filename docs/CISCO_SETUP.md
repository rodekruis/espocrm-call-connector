# Proposed Cisco call-center connection

**Proposal, not a verified configuration.** This extension is experimental;
use an isolated EspoCRM instance and synthetic data only. The Cisco and EspoCRM
administrators must confirm the product versions, call flow, available
variables, request origin and security design before implementation. This
guide does not assert that a particular Cisco deployment can send these
requests directly.

The connector expects two events:

1. `answered`, when the agent picks up: creates or updates a Call and normally
   displays the mapped agent's popup.
2. `ended`, when the call ends: closes that same Call and sets its end time.

It does not accept `incoming` or `ringing`, and does not record unanswered
calls. Send the actual end event if accurate hang-up time is needed; the
stale-call job is only a fallback and cannot know that time.

## 1. Prepare EspoCRM and networking

1. Follow the [administrator installation](../README.md#administrator-installation):
   install the ZIP, create a strong `CallConnectorAccessKey`, configure and
   enable the connector, map each active agent to a User, and grant Call and
   Contact access.
2. Restart the WebSocket service after installation or upgrade and refresh
   already-open operator pages. See the [restart instructions](../README.md#restart-websocket).
   If WebSocket is disabled, EspoCRM uses grouped polling instead.
3. Give the component making requests network access to the EspoCRM Site URL.
   Use HTTPS and a trusted certificate outside local testing. Restrict access at
   the network layer and configure the connector's source IP allow-list for the
   **direct** source IP seen by EspoCRM, including any proxy. Never use
   `localhost` unless the sender runs on the EspoCRM host.
4. Share the connector key through an approved secret-management process. Do
   not put it in a URL, source repository, logs or support ticket. The key is
   not an EspoCRM user password or API key.

## 2. Agree on the call data and sender

Choose a sender that can observe both an agent answer and the relevant call
end. Check whether an agent disconnect, transfer or conference is really the
end of the desired CRM Call in the deployment. Ensure answer is delivered
before end, including when requests are retried.

| Connector field | Required mapping |
| --- | --- |
| `externalCallId` | Stable, unique ID shared by answer and end for this call. Verify its scope and behavior during transfers and conferences; do not assume a UCCX contact ID equals a Finesse dialog ID. |
| `agentLoginId` | For `answered`, the Cisco login mapped to an active EspoCRM user. |
| `callerNumber` | Caller ANI, when available. Withheld numbers may be empty; the popup will not have caller matches. |
| `dialedNumber` | Optional dialed number or hotline identifier. |
| `occurredAt` | Optional event time with timezone; otherwise receipt time is used. See the [API reference](../README.md#call-center-api-reference) for accepted times. |

If the sender cannot provide the same external ID for both events, save the
`callId` returned by `answered` and send it as `espoCallId` with `ended`.
Prove that the ID can be securely carried between the actual components before
relying on this approach. `ended` with neither a matching prior external ID nor
a valid Espo Call ID returns HTTP 400; it will not match on caller number.
Event logs expire according to retention settings, so a late end may require
the Espo Call ID.

## 3. Configure the HTTP requests

The endpoint for both requests is:

```text
POST https://<espo-base-url>/api/v1/CallConnector/event
Content-Type: application/json
X-Call-Connector-Key: <CallConnectorAccessKey>
```

Replace the base URL, key and placeholders using the sender's actual supported
configuration and variable syntax; the angle-bracket examples are not Cisco
substitution syntax. Serialize values as JSON safely. Send a new unique ID for
each distinct call.

**On answer:**

```json
{"event":"answered","source":"cisco","externalCallId":"<shared-call-id>","callerNumber":"<caller-number>","agentLoginId":"<mapped-agent-login>","dialedNumber":"<dialed-number>"}
```

On HTTP 200, retain the returned `callId` if needed and inspect `warnings`.
`unknown_agent` means no operator was uniquely mapped; a 200 does not prove a
popup was delivered.

**On end, using the same ID:**

```json
{"event":"ended","source":"cisco","externalCallId":"<shared-call-id>"}
```

Alternatively, send `{"event":"ended","espoCallId":"<returned-callId>"}`.
The [API reference](../README.md#call-center-api-reference) documents all
fields, response data, warning values and errors.

Use bounded timeouts and retries; a CRM failure must not block call routing.
Retry the same event with the same identifiers, not a new call ID. The
connector's duplicate detection is time-limited, so test refreshes, retries
and delayed delivery against the real call flow; do not assume exactly-once
delivery. Surface failures to the responsible support team without logging
secrets or caller data.

## 4. Validate Cisco-specific implementation

- [Cisco Finesse 15 workflow documentation](https://www.cisco.com/c/en/us/td/docs/voice_ip_comm/cust_contact/contact_center/finesse/finesse_1501/admin/guide/cfin_b_150_cisco-finesse-administration-guide/cfin_m_150_manage-workflows.html)
  documents **When a Call is answered**, **When a Call ends**, and HTTP Request
  actions. For that version workflows are team-level, have a five-variable
  limit per action, may resend answer on browser refresh, and have
  simultaneous-call limitations. Verify these constraints, trigger timing,
  supported substitutions, workflow conditions and team assignment for the
  deployed version. Workflow execution is client-side in the Finesse desktop;
  verify the actual request origin, browser networking and security controls.
- The Finesse documentation above does not establish arbitrary custom-header
  support. The connector also accepts `accessKey` in the JSON body, but a
  shared key in a desktop workflow may be exposed to operators. Do not treat
  it as production-ready. Have the Cisco and security teams approve a
  server-side sender or other secure design.
- [Cisco UCCX Make REST Call](https://developer.cisco.com/docs/contact-center-express/make-rest-call/)
  documents POST bodies, custom headers, response/status variables and
  timeouts; it requires the remote HTTPS certificate in the UCCX trust store.
  Verify that the deployed script has access to the actual answer and end
  signals and their shared ID. Do not send an answer from call arrival alone.

## 5. Test end to end

1. Sign in to EspoCRM as a mapped operator; ensure popups are enabled and the
   user can read the Call. Use a new synthetic call ID and number.
2. Trigger the Cisco answer action. Confirm HTTP 200 and inspect `warnings`;
   confirm the popup appears **without refreshing** and the Call is `Planned`.
   Check WebSocket or polling, mapping and permissions if it does not.
3. Trigger the end action. Confirm HTTP 200 with the same `callId`, and verify
   the Call is `Held` with `dateEnd` set. A duplicate response can have
   `duplicate: true`.
4. Send an end with a different unused ID and no `espoCallId`. Confirm HTTP
   400 and no new Call. Check bad key (401), denied source IP (403) and disabled
   connector (503) in the isolated environment.
5. Test transfers, refreshes, concurrent calls, retry/timeout behavior and a
   CRM outage with the Cisco team. Verify calls still route and that end
   semantics and identifiers are correct. Review the event log and application
   logs without disclosing sensitive data.

Production use requires completing acceptance, privacy and security reviews.
