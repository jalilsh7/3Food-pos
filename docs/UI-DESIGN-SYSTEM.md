# PersiaCoder POS — Minimal Light Design System

## Direction
- Visual direction: Minimal Light
- Information density: Balanced
- Scope: visual presentation only; preserve business logic, API contracts, permissions, persistence, workflows and data models.

## Foundations
- Primary: #087F68 (emerald green)
- Secondary: #4B9B87
- App background: #F7F9F8
- Surface: #FFFFFF
- Main text: #182522
- Muted text: #71807B
- Borders: #E7EDEB
- Warning: #B45309 on #FFF7ED
- Typography: existing IRANYekanWeb FarsiNum stack
- Direction: RTL
- Card radius: 16px / 1rem
- Shadows: subtle, low-contrast elevation only

## Components
- Navigation: white surface, subtle border, active item uses pale emerald background; no heavy gradient.
- Cards: white, fine border, restrained shadow, consistent radius and balanced padding.
- Primary actions: solid emerald, clear contrast, restrained hover feedback.
- Inputs: white surface, subtle border, visible emerald focus ring.
- Tables: muted header surface, clear row separators, subtle hover.
- Page headings: consistent icon mark, title and supporting description.
- Status colors: semantic and consistent; never rely on color alone to convey state.

## Responsive and accessibility rules
- Preserve RTL and Persian typography.
- Maintain usable touch targets and keyboard focus.
- Keep tables horizontally scrollable on narrow screens.
- Respect prefers-reduced-motion.
- Preserve light/dark mode support; Minimal Light is the default visual direction.

## Implementation sequence
1. Shared tokens and primitives (styles, appearance, buttons, cards, fields, headings).
2. Main shell, navigation and dashboard.
3. Sales/POS and order workflows.
4. Menu, inventory, customers and expenses.
5. Reports, SMS, users and settings.
6. Responsive and visual regression review.

## Non-goals
- No API or database changes.
- No changes to calculations, validation, order states, stock behavior, permissions or SMS/WooCommerce workflows.
- No removal or renaming of existing features.
