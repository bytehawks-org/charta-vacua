# Contributing to Charta Vacua

Thank you for your interest in Charta Vacua. The project is at an early stage (milestone M0): the architecture is defined, and code has not started yet.

## Before you start

1. Read the [Foundation](docs/CHARTA-VACUA-FOUNDATION-v0.3.md) and the [ADR index](docs/adr/README.md).
2. Read [`AGENTS.md`](AGENTS.md): its rules apply to human and automated contributors alike.
3. For anything beyond a small fix, open an issue first and describe the problem and the acceptance criteria.

## Language

Code, comments, commit messages, issues, pull requests and documentation are in **English**.

## Decisions: RFCs and ADRs

- A new public contract or a cross-cutting change needs an RFC in `docs/rfc/`.
- A decision with trade-offs needs an ADR in `docs/adr/` (template in the [index](docs/adr/README.md)).
- An ADR is binding only after the maintainers accept it. Do not implement against a proposed ADR as if it were accepted.

## Pull requests

- Keep each pull request small and focused on one change.
- Link the issue and the requirement IDs (R01–R17) it addresses.
- Include tests for new behavior and a regression test for every bug fix.
- Run the quality checks listed in `AGENTS.md` and report the results in the pull request.
- Changes to security, schema ownership, public APIs, dependencies or licensing need a human maintainer review.

## Commit sign-off

Contributions are accepted under the [Apache License 2.0](LICENSE). The project proposes the [Developer Certificate of Origin](https://developercertificate.org/): sign off each commit with `git commit -s`. This becomes mandatory once the project governance is accepted (ADR-002).

## Dependencies

Every significant runtime dependency needs an ADR that covers motivation, license, maintenance, vulnerabilities, transitive dependencies, alternatives and replacement strategy.

## Security issues

Do not open public issues for vulnerabilities. Follow [`SECURITY.md`](SECURITY.md).
