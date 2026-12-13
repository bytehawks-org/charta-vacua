# Security Policy

## Supported versions

Charta Vacua has no release yet. No version is supported for production use. This section will list the supported release lines and their end of support from the first release.

## Reporting a vulnerability

Please do not report security vulnerabilities through public GitHub issues, discussions or pull requests.

Report them privately through GitHub's private vulnerability reporting: open the repository's **Security** tab and select **Report a vulnerability**.

Include, where possible:

- the affected component and version or commit;
- a description of the issue and its impact;
- steps to reproduce or a proof of concept;
- any known mitigation.

Do not include real personal data or production credentials in the report.

## What to expect

- The maintainers acknowledge the report and assess it.
- The maintainers keep the reporter informed about the fix and its disclosure.
- Disclosure is coordinated: the issue is published after a fix or a mitigation is available, and credit is given to the reporter unless they ask otherwise.

Response times and the disclosure window will be defined before the first release.

## Scope

In scope: the code in this repository (core, official modules, reference frontends, tooling).

Out of scope: third-party plugins and themes, which are maintained by their authors, and deployments that are not run by the project.

## Security model notes

PHP plugins, themes and custom functions run in the same process as the core and are **trusted code**. A malicious extension installed by an administrator is not a vulnerability in Charta Vacua. See [ADR-008](docs/adr/ADR-008-extension-trust-distribution.md).
