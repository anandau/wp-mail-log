# Releasing WP Mail Log

How a release is built (D13 A, D14 A). Everything here except the build itself is Anand's: creating the key and the secret, tagging, the beta and publishing to WordPress.org. Claude Code and Codex never tag, never store WordPress.org credentials and never publish.

## What the release workflow does
`.github/workflows/release.yml` runs when a tag `vX.Y.Z` or `vX.Y.Z-suffix` (for example `v2.0.0-beta.1`) is pushed. It:
1. refuses the tag unless the tagged commit is on `main` or `modernization`;
2. builds the admin bundle and the ZIP with `bin/build-package.sh --with-reminder --release X.Y.Z`. The plugin source is `git archive` of the tag (`.gitattributes` decides what ships), plus `admin/build` without source maps, plus the private review reminder installed from the committed `release/composer.lock` (the commit pinned in `release/composer.json`; the build fails if the lock is stale or locks another commit) and Strauss-prefixed into `vendor-prefixed/` (Strauss 0.19.5, as v1.1.6 used 0.19). The build fails if the plugin header `Version`, `WML_VERSION` and readme `Stable tag` are not all `X.Y.Z`, or if anything development-only is in the ZIP;
3. smoke-tests the ZIP on disposable WordPress 6.9 sites (`tests/package/smoke.sh`): a fresh install, and v1.1.6 with a synthetic old log updated in place, and checks that the review reminder loads;
4. attaches `wp-mail-log-X.Y.Z.zip` and its SHA-256 to a GitHub release, marked as a pre-release when the version has a suffix.

It never publishes to WordPress.org.

Every pull request also builds the ZIP (without the reminder, which only the release job can read) and runs the same smoke (`package` CI job).

## One-time setup: read access to the review reminder (Anand)
The reminder lives in the private repository `anandau/review-reminder`. The release job reads it with a read-only deploy key:
1. On your computer, create a key pair with no passphrase, used for nothing else:
   `ssh-keygen -t ed25519 -N '' -C 'wp-mail-log release (read-only)' -f wml-review-reminder-deploy`
2. In `anandau/review-reminder` → Settings → Deploy keys → Add deploy key: paste the contents of `wml-review-reminder-deploy.pub`, title "wp-mail-log release". Leave "Allow write access" **off**.
3. In `anandau/wp-mail-log` → Settings → Secrets and variables → Actions → New repository secret: name `REVIEW_REMINDER_DEPLOY_KEY`, value the contents of the private file `wml-review-reminder-deploy`.
4. Delete both local files.
5. Check it with a dry-run tag on `modernization`: `git tag release-check-1 origin/modernization && git push origin release-check-1`. The Release workflow builds the ZIP with the reminder and smoke-tests it, without a version check or a GitHub release; the ZIP is kept as a workflow artifact. Delete the tag afterwards (`git push origin :release-check-1`).

GitHub does not pass repository secrets to workflows triggered from forks, and the release workflow only runs on tags pushed to this repository (`v*` and `release-check-*`), for commits on `main` or `modernization`.

Optional: tag a release of `review-reminder` and ask for `release/composer.json` to pin that tag instead of commit `d23bc2a`.

## Releasing a version
1. **Version bump (a normal PR into `modernization`):** set the plugin header `Version`, `WML_VERSION` in `wp-mail-log.php` and `Stable tag` in `readme.txt` to the new version (for the beta, `2.0.0-beta.1`), add the changelog entry, and merge after review and CI.
2. **Tag (Anand):** on the merged commit, `git tag v2.0.0-beta.1 && git push origin v2.0.0-beta.1`.
3. **Wait for the Release workflow**, then download the ZIP from the GitHub release and check its SHA-256.
4. **Beta (D14, timing A):** install the ZIP on a few of your own sites for one to two weeks.
5. **Final:** bump to `2.0.0`, merge into `main` as you decide, tag `v2.0.0`, and upload that ZIP to WordPress.org yourself.
