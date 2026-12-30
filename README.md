# crv.api

JSON API for the **Classic Radio Vault** (PHP 8.3, Slim 4): the only program that talks to the `crv` database. The site generator, the site's live features, curators and outside developers all use it the same way, with a key.

## Rules

- **Only this server touches the database,** and only through `api.*` functions. Its login, `crv_api`, can't read a table even if it tried.
- **Every data request needs a key** (`X-API-Key: crv_…` or `Authorization: Bearer crv_…`).
- **Never hard-delete.** Records are deactivated.
- Every write records the logged-in user; writes queue the pages `crv.gen` must rebuild.

## Keys

| Scope | Allows | Who gets it |
|---|---|---|
| `read` | catalogue: genres, shows, episodes, people, characters, search | anyone, self-service |
| `audio` | streaming recordings | issued by an admin |
| `write` | curator and admin changes; tied to a user | issued by an admin |
| `build` | the site generator (rebuild queue) | issued by an admin |

Each key has per-minute and per-day limits (default 60 / 5,000), reported in `X-RateLimit-*` headers; over the limit the API answers **429** with `Retry-After`. A key can be limited to certain browser origins.

**Self-service:** `POST /v1/keys` with `{"email", "name", "purpose"}` e-mails a link (24 h). Opening it issues a read-only key, shown once. In development the e-mail is written to `var/mail/` instead of being sent.

**Admin:**

```powershell
php bin/keys.php list
php bin/keys.php issue --name "Site generator" --scopes read,build --per-minute 600 --per-day 100000
php bin/keys.php revoke crv_Ab3dE6gH
```

Only a SHA-256 of each key is stored; a key can't be shown again, only revoked and replaced.

## Endpoints (v1)

Full description: `GET /v1/openapi.json` (OpenAPI 3.1, also in `docs/`).

| | |
|---|---|
| `GET /v1/health` | status (no key) |
| `POST /v1/keys`, `GET /v1/keys/verify` | self-service keys (no key) |
| `POST /v1/curators` | the site's "Help curate this show" form (no key); stored in `crv.curator_application`. Limits per day: 3 per e-mail, 5 per visitor, 200 in all |
| `GET /v1/key` | your key's scopes and remaining limits |
| `GET /v1/genres`, `/v1/genres/{slug}` | genres; one genre with its shows |
| `GET /v1/shows?genre=&limit=&offset=` | show summaries |
| `GET /v1/shows/{slug}` | full show |
| `GET /v1/shows/{slug}/episodes?sort=number\|title\|released&order=&limit=&offset=` | a show's episodes, paged |
| `GET /v1/shows/{slug}/characters` | a show's characters |
| `GET /v1/shows/{slug}/aired/{YYYY-MM-DD}` | what aired that day |
| `GET /v1/shows/{slug}/on-this-day/{MM-DD}` | episodes first aired on that day, any year |
| `GET /v1/shows/{slug}/categories`, `/v1/shows/{slug}/episode-categories` | a show's own browse categories (with counts); each episode's categories |
| `GET /v1/episodes/{id}/audio` | the episode's public stream address (`audio` scope) |
| `GET /v1/shows/{slug}/character-portraits` | the show's character portraits |
| `POST /v1/characters/{id}/portrait` | set a character's portrait, replacing the old one (`write` scope, key tied to a user) |
| `GET /v1/episodes/{id}`, `/v1/episodes/{id}/characters` | episode; its characters |
| `GET /v1/people?limit=&offset=` | everyone, by sort name |
| `GET /v1/people/{id or slug}`, `/v1/characters/{id}` | person (`/v1/people/chester-morris`); character |
| `GET /v1/stats` | counts for the home page |
| `GET /v1/build/changes`, `POST /v1/build/changes/ack` | rebuild queue (`build` scope) |
| `POST /v1/episodes/{id}/images` | add episode art (`write` scope, key tied to a user): stored unchanged in `ASSETS_ROOT` |
| `GET /v1/search?q=&type=show,person,episode,plot&show=` | search |

Responses: `{"data": …, "meta": {…}}` (lists: `total`, `limit`, `offset`, `next_offset`); errors: `{"error": {"status": 404, "message": "…"}}`.

## Setup

```powershell
composer install
copy .env.example .env      # DB_PASSWORD for crv_api, ADMIN_USER_ID
composer serve              # http://localhost:8081/v1/health (uploads up to 26 MB)
composer test               # runs against the local crv database; every test is rolled back
```

Requires crv.db migrations through `V0007__generator_reads.sql`; the curator form also needs its own (`api.apply_curator`, `api.delete_old_applications`).

The limit per visitor is counted in memory, so PHP needs the APCu extension, switched on. Behind a proxy, the web server must put the visitor's address in `REMOTE_ADDR`, or all visitors share one count.

## Layout

```
public/index.php        front controller
src/App.php             routes, middleware, JSON errors
src/Database.php        api.* function calls only; CV4xx errors become HTTP errors
src/Middleware/         RequireKey (scopes, rate limits), Cors
src/Controller/         Catalog (read), Keys (self-service)
src/Mail/               mailers (file for development)
bin/keys.php            key administration
bin/delete-old-applications.php   daily job: deletes curator applications after 3 months (needs `api.delete_old_applications`)
docs/openapi.json       API description
tests/                  end-to-end tests
```

## Audio

`GET /v1/episodes/{id}/audio` (`audio` scope) answers with the address of the episode's public stream (a recording whose path is an `http(s)` URL, e.g. stream.cbsrmt.com); the browser plays that directly, so the long download and range requests (seeking) never pass through the API.

The site's player uses an audio-only key, limited to the site's origin, that sits in the page:

```
php bin/keys.php issue --name "Site player (audio)" --scopes audio --origins http://localhost:8080,https://<site> --per-minute 600 --per-day 50000
```

A browser sends its Origin, so the key is refused on other sites; scripts that send no Origin are held by the key's limits.
