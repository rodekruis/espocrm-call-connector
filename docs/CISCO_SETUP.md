# Call Connector: proposed Cisco configuration

This is a proposal for a development environment, not a confirmed Cisco
configuration. The Cisco team must verify action types, variable names,
substitution and the origin of HTTP requests for its UCCX and Finesse versions.
Do not use real caller data with the development extension.

Cisco documents a UCCX [Make REST Call](https://developer.cisco.com/docs/contact-center-express/make-rest-call/)
step with JSON POST, custom headers, response data and timeout settings. Its
[Finesse 15 workflow guide](https://www.cisco.com/c/en/us/td/docs/voice_ip_comm/cust_contact/contact_center/finesse/finesse_1501/admin/guide/cfin_b_150_cisco-finesse-administration-guide/cfin_m_150_manage-workflows.html)
documents arrival, answer and end triggers, HTTP actions and variables such as
dialog ID and extension. These are Cisco capabilities, not confirmation of
the versions, configuration or available variables at LRC.

The Finesse 15 guide documents a limit of five variables per action, team-level
workflows, repeat requests after a browser refresh and limitations for
simultaneous calls. Confirm whether those limitations apply to LRC. A UCCX
contact ID is not necessarily the same as a Finesse dialog ID: use a verified
shared identifier or carry the returned Espo Call ID between systems.

## UCCX

At call entry, the script can send an `incoming` event to
`https://<espo>/api/v1/CallConnector/event` using JSON and the
`X-Call-Connector-Key` header. Send a unique contact ID, the caller number and
the dialed number:

```json
{"event":"incoming","source":"uccx-script","externalCallId":"<contact-id>","callerNumber":"<ANI>","dialedNumber":"1760"}
```

Read `callId` from the response and carry it in a call variable available to
Finesse. A request to `/api/v1/CallConnector/lookup?number=<ANI>` with the
same key can return counts for routing; it does not return caller names.
An `ended` event for an abandoned call closes it promptly.

Use a short timeout, such as two seconds, and continue routing on every
failure. Do not retry indefinitely or block a call on the CRM. Verify network
access and certificate trust from the actual HTTP request origin.

## Finesse

Explore HTTP-request actions for ringing, answered and ended events as needed.
Use HTTPS, JSON and no Basic authentication. The cited Finesse guide does not
establish support for arbitrary headers. The endpoint also accepts the key in
the `accessKey` JSON body field, but a shared key in a desktop workflow may be
exposed to operators. Have the Cisco and security teams review secret storage,
request origin, browser/network constraints and alternatives before using it.

```json
{"accessKey":"<key>","event":"answered","source":"finesse","externalCallId":"<dialog-id>","espoCallId":"<espo-call-id>","callerNumber":"<ANI>","agentLoginId":"<agent-login>","agentExtension":"<extension>"}
```

Replace placeholders with variables supported by the actual Finesse version.
Confirm which call variable holds the Espo Call ID, which events are available
and whether the Finesse server, desktop or another component sends each action.
Restrict workflows to the intended hotline. Treat the body key as a secret.

## Validation

First use an isolated CRM and synthetic numbers. Check incoming, answered and
ended events in the administrator event log, including caller number, agent
mapping and Call ID. Confirm that CRM failure does not interrupt call routing.
Do not move to production until the integration, network design and security
review are approved.
