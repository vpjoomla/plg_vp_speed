# VP Speed

Performance suite for Joomla — slim Bootstrap CSS builds, smarter JavaScript loading and resource preloading.

VP Speed rebuilds Bootstrap from the official Sass sources with only the components your site uses, replaces the full Bootstrap stylesheet automatically, and defers external JavaScript — measurable PageSpeed gains without touching code.

This repository contains the source of **VP Speed (Free)**. **VP Speed Pro** adds the Bootstrap Customizer, delay-until-interaction JavaScript, local Bootstrap Icons, the Preload Manager, browser caching and menu assignment — available at [vpjoomla.com](https://vpjoomla.com/extensions/performance/vp-speed).

## Features (Free)

- **Bootstrap Optimizer** — compile a slim Bootstrap bundle with only the modules and components you select. From ~223 KB down to ~21 KB.
- **Automatic replacement** of the full Bootstrap CSS, however your template loads it (Web Asset Manager, legacy API, or a hardcoded link). Bootstrap Icons are preserved.
- **CSS minification.**
- **JavaScript defer** with a per-script exclusion list. jQuery and Joomla core are protected by default.
- **Auto preconnect** to external domains that serve render-relevant resources.

Compilation runs once, when you save the settings — never on a live page view. The bundle is cached by configuration hash and served through the Web Asset Manager.

## Requirements

- Joomla 5.x or 6.x
- PHP 8.1 or newer
- Writable `/media` folder

## Installation

Download the latest `plg_system_vp_speed-x.y.z.zip` from [Releases](../../releases) and install it through **System → Install → Extensions** in the Joomla administrator. Then enable the **System - VP Speed** plugin and configure it under **System → Manage → Plugins**.

## Documentation

Full documentation: https://vpjoomla.com/docs/extensions-docs/vp-speed

## License

GNU GPL v2 or later. See [LICENSE.txt](LICENSE.txt).

Bundled libraries: [scssphp](https://github.com/scssphp/scssphp) (MIT).

---

Made by [VPJoomla](https://vpjoomla.com) · support@vpjoomla.com
