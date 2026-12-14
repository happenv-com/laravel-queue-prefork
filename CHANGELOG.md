# Changelog

All notable changes to `laravel-queue-prefork` are documented in this file. Each section is written automatically from the GitHub release notes when a release is published — do not edit it by hand.

## v1.1.0 - 2026-12-14

<!-- Release notes generated using configuration in .github/release.yml at 42f14adc5966c6241ea7f374eff8c6fc244669bd -->
### What's Changed

#### Features

* feat: report the pool's warnings to the app, and sharpen opcache advice by @webard in https://github.com/happenv-com/laravel-queue-prefork/pull/12

#### Other

* docs: update CHANGELOG for v1.0.3 and v1.0.4 by @webard in https://github.com/happenv-com/laravel-queue-prefork/pull/11

**Full Changelog**: https://github.com/happenv-com/laravel-queue-prefork/compare/v1.0.4...v1.1.0

## v1.0.4 - 2026-12-09

<!-- Release notes generated using configuration in .github/release.yml at 7c9fecef1fcf885f9f48845be3acbe454090d422 -->
### What's Changed

#### Fixes

* fix: say why opcache is off instead of stopping PHP at startup by @webard in https://github.com/happenv-com/laravel-queue-prefork/pull/10

**Full Changelog**: https://github.com/happenv-com/laravel-queue-prefork/compare/v1.0.3...v1.0.4

## v1.0.3 - 2026-12-07

<!-- Release notes generated using configuration in .github/release.yml at ac2b60395caac9f536efcb6842f6533b5411ea2f -->
### What's Changed

#### Fixes

* fix: workers share files an in-place deploy changed in opcache by @webard in https://github.com/happenv-com/laravel-queue-prefork/pull/9

#### Other

* chore(deps): bump trufflesecurity/trufflehog from 3.99.9 to 3.100.1 in the github-actions group by @dependabot[bot] in https://github.com/happenv-com/laravel-queue-prefork/pull/7
* chore(deps): bump zizmorcore/zizmor-action from 0.8.1 to 0.9.2 in the github-actions group by @dependabot[bot] in https://github.com/happenv-com/laravel-queue-prefork/pull/8

**Full Changelog**: https://github.com/happenv-com/laravel-queue-prefork/compare/v1.0.2...v1.0.3

## v1.0.2 - 2026-11-27

<!-- Release notes generated using configuration in .github/release.yml at 1.x -->
### What's Changed

#### Other

* chore(deps): bump trufflesecurity/trufflehog from 3.99.8 to 3.99.9 in the github-actions group by @dependabot[bot] in https://github.com/happenv-com/laravel-queue-prefork/pull/5
* fix: workers write whole lines to the pool's shared stdout by @webard in https://github.com/happenv-com/laravel-queue-prefork/pull/6

**Full Changelog**: https://github.com/happenv-com/laravel-queue-prefork/compare/v1.0.1...v1.0.2

## v1.0.1 - 2026-11-20

<!-- Release notes generated using configuration in .github/release.yml at 1.x -->
### What's Changed

#### Other

* chore(deps): bump the github-actions group across 1 directory with 4 updates by @dependabot[bot] in https://github.com/happenv-com/laravel-queue-prefork/pull/3
* fix: a pause sent while a worker boots no longer kills it by @webard in https://github.com/happenv-com/laravel-queue-prefork/pull/4

### New Contributors

* @dependabot[bot] made their first contribution in https://github.com/happenv-com/laravel-queue-prefork/pull/3

**Full Changelog**: https://github.com/happenv-com/laravel-queue-prefork/compare/v1.0.0...v1.0.1

## v1.0.0 - 2026-11-14

<!-- Release notes generated using configuration in .github/release.yml at 1.x -->
### What's Changed

#### Other

* feat: queue-prefork pool of queue:work workers sharing one opcache by @webard in https://github.com/happenv-com/laravel-queue-prefork/pull/2

### New Contributors

* @webard made their first contribution in https://github.com/happenv-com/laravel-queue-prefork/pull/2

**Full Changelog**: https://github.com/happenv-com/laravel-queue-prefork/commits/v1.0.0
