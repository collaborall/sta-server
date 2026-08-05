# composer.json snippets for ant-backend

These fragments are not a runnable file. Merge them by hand into `ant-backend/composer.json` — the JSON object below is a fenced code block, not a sibling file, so nobody mistakes the explanatory keys for valid composer entries.

## Add to `require`

```json
{
  "require": {
    "collaborall/testbed-sensordata-server": "^0.1"
  }
}
```

Drop the `^0.1` pin once a tagged release exists on Packagist or the private composer registry.

## Add to `repositories` (local development only)

While the package is not yet published, add a path repository so composer can resolve it from the sibling worktree. Remove this entry once the package is on a registry.

```json
{
  "repositories": [
    {
      "type": "path",
      "url": "../sta-server",
      "options": {
        "symlink": true
      }
    }
  ]
}
```

The `url` is relative to `ant-backend/`.
