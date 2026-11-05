# LumoAuth PHP SDK v1.3.0 (`php-v1.3.0`)

**Release Date:** November 5, 2026  
**Tag:** `php-v1.3.0`

## Packages Updated

| Package | Version |
| :--- | :--- |
| `lumoauth/lumoauth` | `1.3.0` |
| `lumoauth/laravel` | `1.3.0` |
| `lumoauth/symfony-bundle` | `1.3.0` |

---

## Improvements & Fixes

### Version Constant & Test Suite Maintenance (`lumoauth/lumoauth`)

- Bumped `LumoAuth::VERSION` in `packages/lumoauth/src/LumoAuth.php` to `'1.3.0'` to align the PHP SDK packages (`lumoauth/lumoauth`, `lumoauth/laravel`, `lumoauth/symfony-bundle`) with the v1.3.0 release train.
- Updated the `LumoAuth::VERSION` assertion in `packages/lumoauth/tests/LumoAuthTest.php` to validate semantic versioning via regular expression (`assertMatchesRegularExpression`) rather than a pinned version string, preventing false test failures across release bumps.

---

## Commit Log (`php-v1.2.0..php-v1.3.0`)

- `0401f23` — `release: lumoauth/*@1.3.0`
- `5ed9610` — `Update version assertion in LumoAuthTest to use regex for flexibility`
