---
version: "1.0"
name: "Educa IA — Swiss Modular Grid Design System"
description: "Structured, modular grid design system for Educa IA academic workspaces. Combines Swiss modernism grid discipline with calm, scannable educational interfaces in full Light and Dark modes."
colors:
  primary: "#0D9488"
  primary-hover: "#0F766E"
  neutral: "#F8FAFC"
  neutral-2: "#E2E8F0"
  neutral-3: "#64748B"
  surface: "#FFFFFF"
  on-surface: "#1F2937"
  dark-surface: "#111827"
  dark-subtle: "#0B1120"
  dark-border: "#1F2937"
  dark-on-surface: "#F3F4F6"
  semantic-danger: "#DC2626"
  semantic-warning: "#D97706"
typography:
  h1:
    fontFamily: System UI stack (-apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif)
    fontSize: 1.5rem
    fontWeight: 700
  body-md:
    fontFamily: System UI stack (-apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif)
    fontSize: 0.9375rem
    fontWeight: 400
  label-caps:
    fontFamily: System UI stack (-apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif)
    fontSize: 0.75rem
    fontWeight: 600
  mono:
    fontFamily: '"JetBrains Mono", ui-monospace, SFMono-Regular, Menlo, monospace'
    fontSize: 0.75rem
    fontWeight: 500
rounded:
  sm: 8px
  md: 12px
  lg: 16px
spacing:
  xs: 8.0px
  sm: 16.0px
  md: 24.0px
  lg: 32.0px
components:
  button-primary:
    backgroundColor: "{colors.primary}"
    textColor: "#FFFFFF"
    rounded: "{rounded.sm}"
    padding: "10px 14px"
---

## Overview

Educa IA adopts a **Swiss Modular Grid** philosophy adapted to pedagogical authoring and evaluation workspaces. Content is organized into uniform, honest containers with equal breathing room, thin `1px` borders, predictable `16px` gaps, and a single Teal accent (`#0D9488`) shared across Filament panels.

For ERCA lesson planning (*Experiencia, Reflexión, Conceptualización, Aplicación*), the modular grid maps naturally onto a **2×2 phase matrix** paired with a locked-on-flight conversational pane: every methodological phase gets equal visual weight and clear micro-labels without visual shouting, debug metadata, or redundant button toolbars.

- **Density:** 5/10 — Balanced for reading and classroom preparation
- **Variance:** 2/10 — Strict modular alignment
- **Motion:** 3/10 — Subtle, transform/opacity only
- **Style:** Structured, Modular, Uniform, Grid-Based
- **Light/Dark:** Full token parity via CSS custom properties (`--sp-*`), zero hardcoded light backgrounds inline

## Colors & Tokens

Always reference CSS custom properties inside custom views so Light and Dark themes remain synchronized:

- **Surface (`--sp-surface`):** `#FFFFFF` (Light) / `#111827` (Dark) — Primary card and input background
- **Subtle Surface (`--sp-surface-subtle`):** `#F8FAFC` (Light) / `#0B1120` (Dark) — Canvas backdrop
- **Muted Surface (`--sp-surface-muted`):** `#F1F5F9` (Light) / `#1E293B` (Dark) — Assistant bubbles and secondary blocks
- **Primary Ink (`--sp-ink`):** `#1F2937` (Light) / `#F3F4F6` (Dark) — High-legibility charcoal/off-white (never pure `#000000`)
- **Muted Ink (`--sp-ink-muted`):** `#64748B` (Light) / `#9CA3AF` (Dark) — Secondary metadata and captions
- **Stroke (`--sp-border`):** `#E2E8F0` (Light) / `#1F2937` (Dark) — Clean `1px` structural dividers
- **Primary Accent (`--sp-accent`):** `#0D9488` (Light) / `#14B8A6` (Dark) — Primary actions, focus rings, active phase markers
- **Accent Tint (`--sp-accent-tint`):** Translucent rgba tint that adapts automatically to dark surfaces without bright boxes

## Typography

- **Headings:** System UI stack, weight `700`, tight tracking (`-0.015em`).
- **Body Copy:** System UI stack, weight `400`, `0.875rem–0.9375rem`, line-height `1.55`, max `72ch` per reading column.
- **Section Micro-Labels:** Uppercase `0.7rem`, weight `600`, letter-spacing `0.04em`, muted ink.
- **Numeric / Scope Values:** `font-variant-numeric: tabular-nums` for page ranges, durations, and versions.

## Layout & Grid Rules

- **Base rhythm:** `8px` (`0.5rem`) unit; `16px` (`1rem`) uniform grid gap across modular cells.
- **Workspace split:** Modular ERCA canvas (`7fr`) + Conversational panel (`5fr`) above `1024px`, collapsing to `1fr` on tablet/mobile with zero horizontal overflow.
- **ERCA Phase Matrix:** 2×2 CSS Grid (`grid-template-columns: repeat(2, minmax(0, 1fr))`, `gap: 16px`), collapsing to `1fr` below `640px`.
- **Corner Radius:** Base `8px` (`--sp-radius`) across cards, buttons, inputs, and thumbnails.

## Interaction, Locking & Feedback

- **Single-Flight Conversational Input:** Submitting a turn immediately locks the text input, attachment trigger, and submit button on both client (optimistic lock) and server (`command_id` / Livewire loading) so users cannot queue accidental duplicate turns.
- **Unified Composer with Drag & Drop:** Image attachment lives inside the input frame as an icon trigger plus drag-and-drop dropzone. Never display raw validator limits (`Hasta 4 · 2 MB...`) permanently in the UI; surface compact `44×44px` preview chips only when files are attached, and show validation messages below in semantic red only on error.
- **Skeletons over Spinners:** Pending AI turns render a geometric shimmer skeleton matching bubble dimensions (`transform` / `background-position`), never circular spinners or unstyled status text.
- **Physics:** `200ms ease-out` transitions on border, opacity, and subtle `-1px` tactile button press.

## Do's and Don'ts

- **Do:** Use CSS custom properties with full `.dark` parity for every surface, badge, and highlight block.
- **Do:** Keep uniform `16px` grid spacing and `1px` crisp borders between cells.
- **Do:** Use Heroicons / clean inline SVGs only.
- **Don't:** Hardcode light hex colors (`#f0fdfa`, `#f1f5f9`, `#ecfdf5`) in `style=""` attributes.
- **Don't:** Expose internal technical identifiers (`thread_id`, UUIDs, raw JSON tabs, validator byte limits) to teachers.
- **Don't:** Use emojis, pure black (`#000000`), `h-screen`, or duplicate giant CTA buttons across adjacent panels.
