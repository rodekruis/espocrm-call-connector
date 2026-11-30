# Call Connector

An experimental EspoCRM extension for connecting contact-centre call events
to CRM Calls. The development package receives authenticated call events,
matches callers and displays an operator-specific call panel. Operators answer
or decline calls in their telephony terminal, not in EspoCRM. The panel supports
linking an existing match, creating a Contact or Account, and appending a note.
Save shows a link to the Call; Cancel closes the panel
without deleting the Call.
It does not create Leads.
The integration is disabled by default.

This is not production-ready: complete configuration and operator
documentation, and full acceptance and security testing are still outstanding.
Do not use real caller data.
The popup currently reveals the number of matching records that an operator
cannot access, although it does not reveal their names.

The extension uses the [EspoCRM extension template](https://github.com/espocrm/ext-template).
The compatibility target is EspoCRM 9.3 and 10; the actual LRC version is not
yet known. See [decisions](docs/DECISIONS.md) and [changelog](docs/CHANGELOG.md).
Draft guides are available for [administrators](docs/ADMIN_GUIDE.md),
[operators](docs/OPERATOR_GUIDE.md) and the [Cisco team](docs/CISCO_SETUP.md).

## Local Docker instance

Docker Compose starts an isolated EspoCRM, database, daemon and WebSocket.
Ports bind only to localhost. Run the following in this directory:

```bash
export DB_ROOT_PASSWORD="$(openssl rand -hex 24)"
export DB_PASSWORD="$(openssl rand -hex 24)"
export ESPO_ADMIN_PASSWORD="$(openssl rand -hex 24)"
docker compose -p call-connector-93 up -d
```

Keep the passwords for the life of the database volume. Visit
<http://localhost:8082> and sign in as `admin` with `ESPO_ADMIN_PASSWORD`.
Use `docker compose -p call-connector-93 logs -f espo` to check installation.
Use `docker compose -p call-connector-93 down` to stop without deleting data.
Re-export the same passwords before starting it again.

For a separate EspoCRM 10 instance, use another project and ports. Do not reuse
the 9.3 volumes for another major version:

```bash
ESPO_VERSION=10.1.1 ESPO_PORT=8084 ESPO_WEBSOCKET_PORT=8085 \
  docker compose -f compose.yaml -f compose.10.yaml -p call-connector-10 up -d
```

Keep those environment variables and both `-f` options for subsequent Compose
commands. The override uses EspoCRM 10's separate data and custom volumes.
It requires Docker Compose 2.24.4 or newer. These instances are for local
testing only, not for real call data.

## Build and install

With Node.js 18+ and npm installed:

```bash
npm ci
npm run extension
```

Upload the ZIP in `build/` through Administration > Extensions. An in-place
upgrade runs the package's install hooks and preserves existing settings and
jobs. The hooks add missing mapping fields to the existing User detail layout
without replacing its other panels. After changing extension files, rebuild and reinstall it
or use the template's `npm run sync` with a separately configured template
development instance. Docker does not automatically sync source files.

The template's `npm run all` creates and replaces its own `site/` directory;
it does not configure this Docker instance. See the upstream template README
for its separate database and development-instance requirements. Before using
`npm run all` or `node build --install`, create an ignored `config.json` with
non-empty `database.password` and `install.adminPassword` values. Use unique,
random credentials and never commit the file.

The template's build dependencies currently report vulnerabilities in
`npm audit`. They are build-time dependencies, not included in the extension
package. Review the audit before using this toolchain in a shared environment.

The panel reads the latest Call description before appending a note and uses
Espo's version check when the Call entity has optimistic concurrency enabled.
Without that Espo feature, simultaneous edits can overwrite each other.
Brand assets and Arabic translations are also still needed before release.

Maintenance jobs sweep stale connector-managed Calls and delete expired event
logs, including soft-deleted events. Calls created by development builds before
the managed marker was introduced are not swept. An uninstall disables the
integration and jobs while retaining Call and event data. After reinstalling an
uninstalled package, re-enable the jobs and integration deliberately.

Agent mapping fields appear on the User form. Notification preference fields
are not yet added to the standard Preferences layout. Ringing notifications
require Call-read access to an unassigned Call; own-only access is insufficient.

## Tests

The unit tests can run in the EspoCRM image without changing the host's PHP
configuration:

```bash
docker run --rm --entrypoint php -v "$PWD:/work" -w /work \
  espocrm/espocrm:10.1.1 vendor/bin/phpunit --bootstrap vendor/autoload.php
```

For integration tests, first install the current package in an isolated
instance. The tests use database transactions and roll back their fixtures.
For the EspoCRM 10 Compose project above:

```bash
docker run --rm --network call-connector-10_default \
  --volumes-from call-connector-10-espo-1 -v "$PWD:/work" -w /work \
  --entrypoint php espocrm/espocrm:10.1.1 \
  vendor/bin/phpunit --no-configuration --bootstrap tests/integration/bootstrap.php \
  --test-suffix Test.php /work/tests/integration
```
