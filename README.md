# Quadica Plugin Suite

Monorepo containing all Quadica WordPress/WooCommerce plugins.

## Plugins

| Folder | Plugin | Description |
|--------|--------|-------------|
| `QPM/` | Quadica Purchasing Management | Vendor management, purchase orders, inventory tracking |

## Structure

```
quadplugin/
├── QPM/                    # Quadica Purchasing Management
│   ├── wp-content/plugins/ # WordPress plugin files
│   ├── docs/               # Documentation
│   ├── tests/              # PHPUnit tests
│   └── ...
├── QPDF/                   # (Future) PDF services
└── ...                     # Additional plugins
```

## Development

Each plugin folder maintains its own:
- `CLAUDE.md` - AI assistant configuration
- `composer.json` - PHP dependencies
- `package.json` - Node dependencies (if applicable)
- `.github/workflows/` - CI/CD configuration

## Adding a New Plugin

1. Create a new folder at the root (e.g., `QPDF/`)
2. Copy the plugin structure from an existing plugin
3. Update plugin-specific configurations
