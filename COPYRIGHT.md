# PersiaCoder POS — Copyright & Proprietary Notice

**Product:** PersiaCoder POS  
**Product identifier:** `PERSIACODER-POS`  
**Core identifier:** `PCPOS-CORE`  
**Notice revision:** 1  
**Year:** 2026  
**Status:** Policy approved for adoption; legal owner details and implementation audit remain to be verified.

## Ownership notice

Copyright © 2026 PersiaCoder. All rights reserved in the original, project-owned parts of PersiaCoder POS, subject to applicable law and the third-party notices and licenses included with the product.

PersiaCoder POS is a commercial software product. Copying, redistribution, resale, sublicensing, or commercial exploitation of project-owned components is permitted only under a written license or other express authorization from the rights holder.

## Scope

This notice applies only to original components created for this product and owned by the rights holder, including original application code, product-specific designs, documentation, build scripts, and release materials where applicable.

It does **not** claim ownership of:
- Open-source libraries, frameworks, fonts, icons, or other third-party materials.
- Customer data, customer branding, or customer-created content.
- Components whose ownership is governed by a separate agreement.

Third-party copyright notices and license terms must be preserved.

## Required engineering practice

1. Add a concise copyright header to substantial, project-owned source files where it is practical and appropriate.
2. Use the exact product name **PersiaCoder POS** in new customer-facing product identity.
3. Use stable internal identifiers such as `PERSIACODER-POS`, `PCPOS-CORE`, `PCPOS-LICENSE-ENGINE`, and `PCPOS-MODULE-ENGINE`; do not rename persisted keys or public API contracts without a compatibility migration.
4. Include product version, build identifier, and a cryptographic hash manifest in release artifacts.
5. Sign official release manifests with a dedicated release-signing key. Keep the private key outside this repository and all customer packages.
6. Retain source history, release archives, build records, invoices/contracts, and dated ownership evidence.

## Suggested source header

Use the syntax appropriate to each language and adjust the component identifier. Do not insert this header into third-party or generated files.

```text
PersiaCoder POS
Copyright (c) 2026 PersiaCoder.
All rights reserved in this original component.
Product: PERSIACODER-POS
Component: <COMPONENT-ID>
```

## Evidence and legal note

A source-code notice is useful notice, but it does not by itself conclusively establish ownership or prevent copying. Ownership depends on applicable law, authorship, employment/contract arrangements, and documented chain of title. Preserve dated development history and written assignments or agreements where relevant. Obtain jurisdiction-specific legal review before publishing final commercial license terms.

## Audit status

This document records the intended policy. It does not assert that every source file has already been updated, that a release-signing system exists, or that legal registration has been completed.
