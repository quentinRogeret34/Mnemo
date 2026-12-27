---
name: Mnemo
description: Cream paper, near-black grotesque, and one swept band of coral, violet, blue and night
colors:
  cream: "#F4F2ED"
  peach: "#FDDFC8"
  coral: "#F76F52"
  violet: "#B141D7"
  blue: "#3343E6"
  night: "#0C196B"
typography:
  display:
    fontFamily: "Inter Tight, Inter, system-ui, sans-serif"
    fontSize: "clamp(2rem, 1.6rem + 1.6vw, 2.75rem)"
    fontWeight: 600
    lineHeight: 1
    letterSpacing: "-0.035em"
  body:
    fontFamily: "Inter, system-ui, sans-serif"
    fontSize: "0.9375rem"
    fontWeight: 400
    lineHeight: 1.55
  code:
    fontFamily: "Geist Mono, ui-monospace, Menlo, monospace"
    fontSize: "0.92em"
rounded:
  sm: "4px"
  md: "6px"
  lg: "12px"
spacing:
  sm: "8px"
  md: "16px"
  lg: "24px"
  xl: "36px"
components:
  button-primary:
    backgroundColor: "{colors.blue}"
    textColor: "#FDFCF9"
    rounded: "{rounded.md}"
  nav-item-current:
    backgroundColor: "#0C0C0C"
    textColor: "{colors.cream}"
    rounded: "{rounded.md}"
  count-alert:
    backgroundColor: "{colors.coral}"
    textColor: "#0C0C0C"
    rounded: "{rounded.sm}"
---

## Overview

A poster turned into a tool: paper, large tight titles, and one band of colour swept across it. The band is for moments (sign-in, an empty screen, the header of the README). Working screens stay on paper, with hairlines and ink.

The tokens live in `assets/styles/tokens.css`, in OKLCH, each with its light and its dark value. That file wins over this one.

## Colors

- Light is the cream end of the band, dark its night end: a dark screen is a deep blue, not a grey.
- The accent is blue by default. Violet, coral and night can be chosen in Appearance: use `--color-accent`, never a colour by its name.
- Coral marks what waits for a human. Errors have their own red.
- Each type of memory has a colour, always with its icon and its label.
- Charts use `--color-series` and `--color-series-2`, checked for colour blindness on both backgrounds.
- Text holds 4.5:1, controls 3:1.

## Typography

Titles in Inter Tight, tight and near black. Text in Inter. Geist Mono for what a machine wrote or reads: paths, slugs, dates, counts. Never for a sentence.

## Layout

A sidebar of 15rem, a page title, then rows separated by hairlines. No card around a list. Labels on the left, content on the right, dates at the end of the line. Below 56rem the sidebar opens over the page and tables become stacked rows.

## Elevation & Depth

Flat. One shadow, `--shadow-pop`, for what floats above the page: menu, dialog, toolbar of the graph.

## Shapes

Radius of 4, 6 or 12px, by size. The grain of the poster stays inside the band.

## Components

- **Memory row**: one line of 2.5rem. Type, text cut with an ellipsis, project and number of files, date. The whole row opens the memory, which shows the full text.
- **Review**: the memories in conflict side by side, the reason, one primary action.
- **Buttons**: one primary per section. A destructive action is outlined in red and asks for confirmation.

## Do's and Don'ts

- Do write the interface in short sentences, in the words of the user.
- Do keep long project names whole: they wrap, they are not cut.
- Don't use the band as the background of a working screen, nor a gradient on text.
- Don't tell a state by colour alone.
