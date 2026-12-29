# Automating Hook Installation

Ensure every team member gets git hooks installed automatically when they run `composer install`.

## Add to composer.json

```json
"scripts": {
    "git-hooks": "@php -r \"getenv('CI') || getenv('COMPOSER_DEV_MODE') === '0' || passthru('php vendor/bin/alfil hook');\"",
    "post-update-cmd": "@git-hooks",
    "post-install-cmd": "@git-hooks"
}
```

Now `composer install` and `composer update` install the hooks in every clone, and nobody has to remember to do it. `composer git-hooks` does the same by hand.

The script does nothing in two cases:

- **In CI**, where nobody commits. GitHub Actions, GitLab CI and most other services set the `CI` variable. If yours does not, define it in the pipeline.
- **With `composer install --no-dev`**, which does not install Alfil because it is a development dependency. Composer sets `COMPOSER_DEV_MODE` to `0` then. This covers what `CI` does not: a deployment run on the server itself, or a `docker build`, which does not receive the variables of the pipeline.

!!! note
    With `CI` defined on your own machine the hooks are not installed, and nothing says so. Run `vendor/bin/alfil hook` by hand there.

### Deployments

!!! warning "Do not call `vendor/bin/alfil hook` directly in `post-install-cmd`"
    With the bare command, `composer install --no-dev` ends with exit code `127` (`vendor/bin/alfil: not found`) and stops the deployment. Earlier versions of this page recommended it.

`composer install --no-dev --no-scripts` avoids the error too, but every pipeline has to remember the flag, and it skips the rest of the project's scripts as well.

### What it does not cover

A developer can still install with `--no-scripts` or commit with `git commit --no-verify`: git gives no way to force a hook on a clone. Run the same flow in CI (`alfil flow qa`), so that what was not checked in the commit is checked there. See [CI/CD Integration](ci-cd.md).

## PHP < 8.1

If your project needs to support PHP < 8.1, combine the `ComposerUpdater` script with hook installation:

```json
"scripts": {
    "git-hooks": "@php -r \"getenv('CI') || getenv('COMPOSER_DEV_MODE') === '0' || passthru('php vendor/bin/alfil hook');\"",
    "post-update-cmd": ["Wtyd\\Alfil\\Utils\\ComposerUpdater::phpOldVersions", "@git-hooks"],
    "post-install-cmd": ["Wtyd\\Alfil\\Utils\\ComposerUpdater::phpOldVersions", "@git-hooks"]
}
```

## Verify

After setup, any team member can verify their hooks are correctly installed:

```bash
alfil status
```

This shows whether hooks are **synced**, **missing**, or **orphan**.

## Commit the hooks directory

The `.alfil/hooks/` directory must be committed to version control (`.githooks/` if the project installed its hooks before 4.1 and has not [moved them](../cli/hook.md#moving-the-hooks-from-githooks)). The scripts inside are universal — they call `alfil hook:run <event>` and resolve flows/jobs from the configuration at runtime. Changing the flows or jobs of an event needs no regeneration; a new event does, and the next `composer install` takes care of it.
