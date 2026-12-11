# Security policy

## Reporting a vulnerability

Please report vulnerabilities **privately**. Do not open a public issue, pull request or
discussion for a suspected vulnerability.

Send your report to: [TODO: insert contact manually]

Include, where you can:

- the package version and the PHP and Laravel versions;
- what the problem is and what an attacker could do with it;
- the steps or a minimal payload to reproduce it, using placeholder data only.

Never include real secrets, tokens, personal data or rows from a real `activity_log` table.

## Supported versions

| Version | Security fixes |
|---|---|
| The current MAJOR release | Yes |
| Earlier MAJOR releases | Not yet decided: support for a previous MAJOR is decided when v2 is planned |

Fixes are released as new versions; published tags are never changed. A security fix may tighten
input validation (for example a hardened rule or the input sanitiser) in a PATCH release. It is
listed under **Security** in the [CHANGELOG](CHANGELOG.md), with a note on what input is now
rejected, so that products can check their front-ends.

## What happens after you report

1. We acknowledge your report. [TODO: acknowledgement time]
2. We confirm the problem and assess its impact on the supported versions.
3. We prepare a fix and release it as a new version.
4. We publish the CHANGELOG **Security** entry, and credit you if you want to be credited.

Please give us a reasonable time to release a fix before disclosing the issue publicly.
