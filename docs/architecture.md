# Architecture

## Purpose

This repository contains the MU plugin layer used by VIP Go WordPress environments.

## Load path

- `000-vip-init.php`: early bootstrap.
- `001-core.php` + `001-core/`: core platform behavior.
- Root plugin entry files (`security.php`, `vip-mail.php`, `vip-rest-api.php`, etc.) load feature-specific modules.
- `z-client-mu-plugins.php`: client plugin loader.

## Code layout

- `lib/`: shared libraries/helpers used across modules.
- `cache/`, `vip-cache-manager/`: cache variation + purge orchestration.
- `security/` and `security.php`: auth hardening, login/lost-password protections.
- `files/`: files API integration and helpers.
- `config/`: config sync and indexing helpers.
- `wp-cli/`: WP-CLI commands.
- `tests/`: root PHPUnit tests (`tests/bootstrap.php` wires the MU stack).
- `__tests__/e2e/`: Playwright tests against a VIP dev environment.

## External/upstream code boundaries

These paths are external code (submodules/upstreams) and should only be changed intentionally:

- `advanced-post-cache/`
- `http-concat/`
- `jetpack/`
- `lightweight-term-count-update/`
- `rewrite-rules-inspector/`
- `search/elasticpress/`
- `wp-parsely/`

If you need to update one of them, use its upstream workflow instead of ad-hoc edits.

## Runtime dependencies

- WordPress + MySQL.
- Memcached/object-cache path (see `.devcontainer/docker-compose.yml` and `drop-ins/wp-memcached/`).
- Optional Elasticsearch-dependent paths (search and e2e env setup).
- Optional external APIs behind config constants (Akismet, VIP Auth, purge APIs, SMTP).

## Next docs

- [Setup](setup.md)
- [Testing](testing.md)
- [Release](release.md)
- [Agent guide](../AGENTS.md)

## Connector Controls runtime reporting

Connector Controls defines the provider API-key constant from the managed
credential during integration configuration. Existing nonempty environment
variables and nonempty string PHP constants retain precedence; customer constants
are never redefined. Managed database credential options remain inert.

The AI Client normally discovers the constant when registering the provider.
Direct registry injection at `wp_connectors_init` is reserved for two fallback
cases: an empty environment variable masks the chosen constant, or an existing
empty/non-string constant cannot be replaced. No environment variables are
changed. With no managed assignment, no managed credential is supplied; an
existing valid customer constant can still receive the empty-environment fix.

Constants created by Connector Controls are reported as `integration`; pre-existing
customer constants are reported as `php_constant`. This distinction describes
credential ownership, while the actual AI Client registry value determines what
is reported. The normal constant path preserves explicit authentication installed
by other code; an unrecognized registry value is reported as `unknown`.

On the WordPress Connectors screen, the OpenAI, Anthropic, and Google descriptions
also explain credential management in VIP Integration Center. The integration
uses the supported `wp_connectors_init` unregister/modify/register pattern,
preserving each connector's existing description and other metadata. Descriptions
reflect the AI Client source at connector initialization, after credential fallbacks run: managed,
environment variable, customer constant, no credential, unavailable provider, or
unknown source. Missing connectors and custom connectors are left alone.
Core's field help and read-only markers remain unchanged, including its constant
label; the card description supplies the management context. Like SDS reporting,
this does not verify provider acceptance of a key. Code that replaces authentication
after connector initialization can change the runtime source after this metadata
snapshot; SDS observes the registry again when collecting its report.

The existing Site Details Service (SDS) report includes `connector_controls` with
an `active` flag and per-provider `source` and `status` enums. The reporter inspects
the actual registry authentication: integration, environment variable, PHP
constant, no credential, or unknown source. Missing providers are reported
separately. If another plugin replaces the authentication with an unrecognized
value, the source becomes unknown. A switched blog cannot report another blog's
registry; its report is null until a request initializes that blog normally.

No key, key fragment, fingerprint, or authentication object enters this payload.
Collection reads request-local state without an additional HTTP request or
option write. It uses SDS's existing timestamp, change detection, scheduled
uploads, and heartbeats. The Integration Center displays the last observed
source, including stale or unavailable observations; this is not confirmation
that a provider accepts the key or that a newly saved assignment has propagated.

## Jetpack SSO session metadata

`wpcom-vip-two-factor/is-jetpack-sso.php` attaches `vip_jetpack_sso` and `vip_jetpack_sso_two_step` to the WordPress session created after `jetpack_sso_handle_login`. Only that user's first newly created session receives the flags; subsequent password sessions do not inherit them. The predicates return the current user ID or `false` and read metadata only from that user's valid authentication or logged-in cookie session. Two-step status requires both flags. Expiry and revocation follow the WordPress session.

Legacy SSO marker cookies are ignored. Existing sessions remain logged in but need a fresh Jetpack SSO login to receive the metadata and regain the WordPress.com two-step exemption. Users without local two-factor configured can have capabilities restricted until then. The exemption continues to follow the positive WordPress.com `two_step_enabled` result; this change does not alter the separate `jetpack_sso_accept_wpcom_2fa` local-challenge policy.

## SMS two-factor codes

`wpcom-vip-two-factor/sms-provider.php` sends and checks codes through VIP Auth (`class-vip-auth-code-service.php`). It needs a URL and a token in `site['vip-auth-2fa-code']` of `VIP_SERVICES_AUTH_TOKENS`, and the ID of the site in `VIP_GO_APP_ID`; without them, no code can be sent. On VIP, the SMS provider is registered anyway, so users with SMS see an error when they log in instead of skipping the second factor, and the profile says that SMS isn't available instead of asking for a number. Elsewhere, it is not registered. Only one code per user is sent at a time, so a slow send can't replace the challenge of a newer code. If a code can't be checked, for example during an outage, the login form shows why and the attempt doesn't count as a wrong code.

Codes for unverified numbers are limited per user, number and site.

## Tracks private IPv4 policy

Both the platform Tracks event builder and the legacy Parse.ly Tracks builder
remove RFC 1918 private IPv4 addresses from `_via_ip`: `10.0.0.0/8`,
`172.16.0.0/12`, and `192.168.0.0/16`. Public addresses, including the neighbors
of the 172.16/12 range, are preserved. This local filtering contract does not
define filtering for other reserved IPv4 ranges or IPv6, or establish how
the remote ingestion service handles an address.
