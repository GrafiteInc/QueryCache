# Change Log - Grafite QueryCache
All notable changes to this project will be documented in this file.
This project adheres to [Semantic Versioning](http://semver.org/).
----

## [v1.7.0] - 2026-11-28

### Test
- derive aggregate SQL in cache-key assertions

### Feature
- cache pluck/exists, tag-aware memo, versioned invalidation
- add memo row cap and versioned invalidation

### Fix
- register cache observers without clobbering booted
- read detach IDs from pivot table only
- propagate cache settings to derived queries

### Build
- drop Laravel 11 support

## [v1.6.0] - 2026-10-02

### Feature
- performance & style

## [v1.5.0] - 2026-06-29

### Feature
- performance enhancements

## [v1.4.0] - 2026-04-09

### Fix
- switched to booted method for L13 support

## [v1.3.0] - 2026-03-05

### Feature
- adding memo to the caching element

### Chore
- update readme

## [v1.2.0] - 2025-08-25

### Refactor
- removing memo due to complications

## [v1.1.0] - 2025-06-13

### Fix
- adjustments for laravel versions and memo

### Chore
- Merge branch 'main' into develop
- Changelog.md update

### Feature
- memoization for even faster caching

## [v1.0.3] - 2025-06-12

### Chore
- added support for Laravel 11

## [v1.0.2] - 2025-05-31

### Fix
- issue with missing functions

## [v1.0.1] - 2025-05-31

### Chore
- badge improvements
- maintenance scoring adjustments

## [v1.0.0] - 2025-05-30
