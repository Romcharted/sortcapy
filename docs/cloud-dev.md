# Working in a Claude Code cloud session

Claude Code cloud sessions run in a container that differs from a developer machine in four ways that break `wp-env` out of the box. `tools/cloud/setup.sh` fixes them **inside the session container only**: it contains no secret, changes nothing in the repository's behaviour, and does nothing on a developer machine or in GitHub Actions.

## What goes wrong without it

| Problem in the cloud container | Symptom | Fix applied by `tools/cloud/setup.sh` |
| --- | --- | --- |
| Anonymous Docker Hub pulls are rate-limited | `429 Too Many Requests` on `wordpress`, `mariadb`, `phpmyadmin` | Pulls the same images from `mirror.gcr.io` (Google's Docker Hub mirror) and tags them with their Docker Hub names; wp-env falls back to local images |
| HTTPS from containers goes through the sandbox proxy, whose CA the images do not trust | wp-env's image build cannot download Composer; WordPress cannot reach wordpress.org | Adds the sandbox CA (`/root/.ccr/ca-bundle.crt`) to the WordPress and WP-CLI images, and maps the `sortcapy-cloud-ca.php` must-use plugin so WordPress' HTTP API uses the system CA bundle |
| The session runs as `root`, and wp-env runs containers as the host user | Apache refuses to start as root; WP-CLI refuses to run as root; wp-admin cannot install a plugin zip | Adds an entry point to both images that runs Apache as `www-data` with a shared umask and makes `wp-content` and its `plugins`, `themes`, `languages`, `uploads` and `upgrade` folders writable, and sets `WP_CLI_ALLOW_ROOT=1` in the CLI image |
| The GitHub API, where Packagist points Composer's downloads, is refused for repositories outside the session (git reads are allowed) | `composer install` fails with "Could not authenticate against github.com" | Rebuilds every GitHub package of `composer.lock` with a one-commit `git fetch` + `git archive` and stores it in Composer's cache under the key Composer expects (`tools/cloud/seed-composer-cache.php`); Composer then installs normally from its cache |

The images are labelled with a hash of the CA bundle and a revision number, so they are rebuilt only when needed.

## When it runs

- `npm run env:start` and `npm run env:reset` call `tools/cloud/run-if-cloud.mjs` first. It runs `setup.sh` only when it detects a Claude Code cloud container (`CLAUDE_CODE_REMOTE=true` or `/root/.ccr/ca-bundle.crt` present) and never when `CI` or `GITHUB_ACTIONS` is set. On a developer machine it does nothing, on every operating system.
- It can also run in the cloud environment's **setup script** (environment settings > Setup script), so the images are ready when the session starts. The setup script starts one directory above the repository:

  ```bash
  cd sortcapy && bash tools/cloud/setup.sh --images-only || true
  ```

  `--images-only` seeds Composer's cache and prepares the Docker images but does not write the override files (they are written by the first `npm run env:start`).
- Before the first `composer install` of a session, if the setup script did not run: `bash tools/cloud/setup.sh --images-only`.

## Files it writes (git-ignored)

- `.wp-env.override.json` and `.wp-env.test.override.json`: map `tools/cloud/sortcapy-cloud-ca.php` as a must-use plugin. If one of these files exists and was not written by the script, it is left untouched.

## Also needed in the cloud

- Run Composer with `COMPOSER_ALLOW_SUPERUSER=1` (the session is root; without it Composer disables the plugins that install the PHPCS standards and the PHPStan extension). Add it to the environment variables of the cloud environment, or prefix the commands.
- The Docker daemon is started by `setup.sh` if it is not running.

## Using a real API key in a cloud session

A real key is only needed to check one real call by hand. Automated tests and screenshots never use it: the E2E site (:8889) answers every Jev request with the mock `tests/e2e/fixtures/sortcapy-e2e-jev-mock.php`, and PHPUnit scripts its own responses.

1. Add the key as an **environment variable of the cloud environment** (environment settings, not the repository), for example `SORTCAPY_OPENROUTER_API_KEY`. Never paste it in the chat, a file of the repository, a commit, a pull request or an issue.
2. Store it in the **dev site** (:8888), encrypted, by piping it to WP-CLI through standard input. `wp-env run` forwards standard input, and the key never appears in an argument, the shell history or the output (only its fingerprint is printed):

   ```bash
   printenv SORTCAPY_OPENROUTER_API_KEY | npx wp-env run cli wp sortcapy key set openrouter
   npx wp-env run cli wp sortcapy key test --provider=openrouter
   ```

3. Check that only the ciphertext is stored, without printing the key:

   ```bash
   npx wp-env run cli wp db export - | grep -c -F "$SORTCAPY_OPENROUTER_API_KEY"   # must print 0
   ```

4. Remove it when done: `npx wp-env run cli wp sortcapy key delete openrouter` (or `npm run env:reset`).

To try the read-only "Defined in wp-config.php" field, use a **fake** key: `npx wp-env run cli wp config set SORTCAPY_TYPESAFE_API_KEY sk-fake-key`, then `wp config delete SORTCAPY_TYPESAFE_API_KEY`. Do not do this with a real key: `wp config set` prints the value it writes.

## Screenshots

The WordPress sites of a cloud session are not reachable from the outside, so changes to the UI are shown with Playwright screenshots. Every E2E spec saves its screenshots in the folder named by `SORTCAPY_SCREENSHOTS_DIR`, with fake keys and mocked answers; `artifacts/` is ignored by Git:

```bash
SORTCAPY_SCREENSHOTS_DIR=artifacts/screenshots npx playwright test tests/e2e/settings.spec.ts
```

`docs/screenshots/` keeps one current screenshot per screen (`<screen>.png`), the ones the README shows. `npm run screenshots` retakes the main admin screens there; replace any other one by copying a fresh capture over it.
