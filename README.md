# StructArmed

<p align="center">
    <img src="./docs/assets/images/structarmed-universal.webp" alt="StructArmed" width="275">
</p>

<p align="center">
    Ultra-fast configurable PHP architecture guards: define your layers and rules, then keep them enforced.
</p>

[![Latest Version](https://img.shields.io/github/release/boundwize/structarmed.svg?style=flat-square)](https://github.com/boundwize/structarmed/releases)
[![ci build](https://github.com/boundwize/structarmed/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/boundwize/structarmed/actions/workflows/ci.yml)
[![Code Coverage](https://codecov.io/gh/boundwize/structarmed/branch/main/graph/badge.svg)](https://codecov.io/gh/boundwize/structarmed)
[![PHPStan](https://img.shields.io/badge/style-level%20max-brightgreen.svg?style=flat-square&label=phpstan)](https://github.com/phpstan/phpstan)
[![Downloads](https://poser.pugx.org/boundwize/structarmed/downloads)](https://packagist.org/packages/boundwize/structarmed)

![Windows](https://img.shields.io/badge/Windows-supported-0078D6?logo=windows&logoColor=white&labelColor=555555)
![macOS](https://img.shields.io/badge/macOS-supported-C084FC?logo=apple&logoColor=white&labelColor=555555)
![Linux](https://img.shields.io/badge/Linux-supported-FCC624?logo=linux&logoColor=black&labelColor=555555)

## Ultra-fast Analysis

StructArmed is ultra-fast, even on large codebases.

<p align="center">
    <img src="./docs/assets/images/ultra-fast.svg" alt="StructArmed benchmark comparisons against Mago Guard and Deptrac" />
</p>

<p align="center">
  See the <a href="https://github.com/carthage-software/php-toolchain-benchmarks/pull/6">PHP toolchain benchmarks</a>
</p>

## Overview

StructArmed turns architecture decisions into executable checks. It's already used by projects such as [CakePHP](https://github.com/cakephp/cakephp/blob/5.4.4/structarmed.php), [CodeIgniter4](https://github.com/codeigniter4/CodeIgniter4/blob/v4.7.6/structarmed.php), [Spiral](https://github.com/spiral/framework/blob/3.18.2/structarmed.php), [Mezzio](https://github.com/mezzio/mezzio/blob/3.29.0/structarmed.php), [Testo](https://github.com/php-testo/testo/blob/0.10.56/tools/structarmed/structarmed.php), [Mockery](https://github.com/mockery/mockery/blob/1.6.x/structarmed.php), and [Psalm](https://github.com/vimeo/psalm/blob/7.45.0/structarmed.php).

Start with presets for PSR, MVC, DDD, SOLID-inspired design checks, or KISS method limits, then tune or extend the rules in native PHP.

## Sponsors

Support StructArmed's development and have **your company's logo** featured here. Learn more about [sponsorship opportunities](SPONSORSHIP.md).

<!-- Replace the placeholders and uncomment when adding a sponsor.
<p align="center">
  <a href="SPONSOR_WEBSITE_URL">
    <img src="./docs/assets/images/sponsors/SPONSOR_LOGO.svg" alt="SPONSOR_NAME" width="180">
  </a>
</p>
-->

## See It in Action

Spot architecture violations directly in your terminal:

<p align="center">
    <img src="./docs/assets/structarmed-showoff.svg" alt="StructArmed violation">
</p>

## Quick Start

```bash
composer require --dev boundwize/structarmed
vendor/bin/structarmed init --preset=psr4
vendor/bin/structarmed analyse
```

## Documentation

Documentation is available online, with source files kept in this repository:

- Documentation site: <https://boundwize.github.io/structarmed/>
- Documentation source: [docs/](docs/index.md) for local edits and GitHub Pages publishing.

## Community Ecosystem

Explore community projects built around StructArmed.

<table>
  <tr>
    <th>Project</th>
    <th>Description</th>
  </tr>
  <tr>
    <td nowrap><a href="https://skie.github.io/structarmed-vizualize/">StructArmed Explorer</a></td>
    <td nowrap>Explore structarmed.php as an interactive layer-dependency graph in your browser.</td>
  </tr>
  <tr>
    <td nowrap><a href="https://github.com/Crustum/structarmed-cakephp">StructArmed CakePHP</a></td>
    <td nowrap>CakePHP 5 presets for MVC and commands, with plugin namespace support.</td>
  </tr>
  <tr>
    <td nowrap><a href="https://llaville.github.io/sarif-php-converters/1.9/converter/structarmed/">SARIF PHP Converters for StructArmed</a></td>
    <td nowrap>Convert the StructArmed JSON report to SARIF for code scanning tools and SARIF viewers.</td>
  </tr>
  <tr>
    <td nowrap><a href="https://github.com/jakzal/toolbox">Jakzal's PHP Toolbox</a></td>
    <td nowrap>Use StructArmed alongside other PHP QA tools, listed under architecture tools.</td>
  </tr>
  <tr>
    <td nowrap><a href="https://github.com/MammatusPHP/structarmed">Mammatus StructArmed</a></td>
    <td nowrap>StructArmed preset, architectures, and rules for Mammatus applications.</td>
  </tr>
</table>

## Contributing

Contributions are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md) for setup, tooling, and pull request expectations.

## License

StructArmed is released under the [MIT License](LICENSE).
