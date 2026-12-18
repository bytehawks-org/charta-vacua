# Vendored Swagger UI assets

These files are an unmodified subset of the npm package `swagger-ui-dist`. Charta Vacua serves them at `/api/docs` (ADR-010 revision 2, "Serving and Swagger UI"). No CDN is used.

- Package: `swagger-ui-dist` 5.36.0
- License: Apache-2.0 (`LICENSE`, `NOTICE`). The licenses of the bundled third-party code (MIT, BSD-3-Clause, and DOMPurify under Apache-2.0) are in `swagger-ui-bundle.js.LICENSE.txt`.
- Source: `https://registry.npmjs.org/swagger-ui-dist/-/swagger-ui-dist-5.36.0.tgz`
- Tarball integrity (as published by the registry and verified on download, 2026-12-18): `sha512-Lt6/Kb0gXmLdiabLhvso4VdJP9V7qJWB0zh0gzeXUV3+CMOTzMmvpJRSXN7EAjfwixwmoi9ezDbLHiexC7lA9A==`

SHA-256 of each file:

| File | SHA-256 |
| --- | --- |
| `LICENSE` | `cfc7749b96f63bd31c3c42b5c471bf756814053e847c10f3eb003417bc523d30` |
| `NOTICE` | `0d20d1adef18aee3f40dd258172155521ce702ac445cb5f7b7d60ed32dad2fb2` |
| `swagger-ui-bundle.js` | `b164c5a22535e40dae08c00271674a67e437ec195098c55fcedf8ffac7ac3c88` |
| `swagger-ui-bundle.js.LICENSE.txt` | `37eb6e7e59aed57b2c1acf076574b818ea07b74265717e0bd67b59e0baf9abbb` |
| `swagger-ui.css` | `7eb9f5a125e4bc9b3f0b71869b66d1a3d7c501f972f53d44ef91c2ae6c5bda5e` |

Source maps are not vendored. `swagger-ui.css` still names `swagger-ui.css.map`; the route does not exist, so a browser developer tool gets a 404.

The bundle contains the default validator URL `https://validator.swagger.io`. The Charta Vacua initializer sets `validatorUrl: null`, so the page makes no external request.

## Update procedure

1. Download the new tarball from the npm registry and compare its SHA-512 with the `dist.integrity` value of the registry metadata.
2. Review the licenses in `swagger-ui-bundle.js.LICENSE.txt` and search the bundle for new hard-coded hosts.
3. Replace the five files, update the version and the hashes above, and run the Swagger UI tests.
