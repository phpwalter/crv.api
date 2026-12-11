# crv.api

JSON API for the **Classic Radio Vault** (PHP 8.3, Slim 4).

Used by:
- the public pages' **live listings** (episode and cast sorting/filtering/paging), **search**, and the **audio player**
- the **admin/curator app** (`crv.fe/admin`)

The full architecture is in [crv.gen/docs/ARCHITECTURE.md](https://github.com/phpwalter/crv.gen/blob/main/docs/ARCHITECTURE.md).

## Rules

- **Stored procedures/functions only.** `Crv\Api\Database` only exposes `select()` (set-returning functions) and `call()` (procedures). There's no raw SQL against tables.
- **Never hard-delete.** Deletes call procedures that set `is_active = false`.
- Every write records `modified_by` as the logged-in user. Writes also queue the affected pages so `crv.gen` rebuilds them.
- Curators may change only the shows assigned to them. The database enforces this inside the procedures, not only the API.

## Setup

```powershell
git clone https://github.com/phpwalter/crv.api.git
cd crv.api
composer install
copy .env.example .env      # then edit .env
composer serve              # http://localhost:8081/api/health
```

## Layout

```
public/index.php    front controller (all requests)
src/Config.php      .env settings
src/Database.php    stored-procedure access
src/Controller/     one controller per resource (shows, episodes, people, search, auth, …)
src/Middleware/     auth, CORS, curator permissions
```

## Audio

The API returns audio URLs as `AUDIO_URL_BASE` + the recording's relative path from the database. The web server maps `AUDIO_URL_BASE` to `AUDIO_ROOT`, with range requests enabled so the player can seek. Dev and production differ only in `.env` and that one web-server mapping.
