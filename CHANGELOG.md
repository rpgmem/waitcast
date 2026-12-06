# Changelog

All notable changes to **WaitCast** are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Added

- **The plugin's skeleton, tooling and CI** (#2). The main file with its inline autoloader, the guard tests the sibling plugins run (version, floors, licence, autoloader, suppressions, uninstall, translations) and the gates: PHPUnit on PHP 8.3 and 8.4 and on the WordPress floor, PHPStan, PHPCS, ESLint, Stylelint, Vitest and CodeQL.
