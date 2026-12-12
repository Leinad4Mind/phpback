# PHPBack Helm chart

The chart reuses the Nginx and PHP-FPM pod layout from the [Uservoice chart](https://github.com/Ru13en/goldtuganime/tree/main/helms/uservoice) and the existing [PHPBack production Dockerfile](../../docs/deploy-example/Dockerfile.php). The release image contains the compiled frontend and production PHP libraries.

## Database and storage

Use an existing MySQL or MariaDB database. The chart reads the existing `uservoice-secrets` Secret in the release namespace. It expects `DB_HOST`, `DB_NAME`, `DB_USER` and `DB_PASSWORD`. The image also accepts `DB_PORT`, `DB_PREFIX`, `DB_DRIVER`, `DB_PCONNECT`, `DB_DEBUG`, `DB_CHAR_SET`, `DB_COLLAT`, `DB_SWAP_PRE` and `DB_STRICTON`. The legacy `mysqli` spelling and prefixes such as `voice_` work with the same Secret. Explicit CodeIgniter environment variables take precedence.

The chart runs migrations and seeds missing defaults before enabling traffic. For a new database, open `/install` once to create the founder account. Existing sites keep their administrator accounts. Set `database.migrate: false` if you run migrations separately.

The chart persists `writable/`, including uploads, cache, logs, debug toolbar files and sessions. The default claim is `<release>-writable` and uses the cluster's default storage class. Set `persistence.storageClass` to select another class or `persistence.existingClaim` to mount a claim you already manage. Use `persistence.subPath` if `writable/` is a subdirectory on that claim. The generated PVC is retained when the chart is uninstalled.

## Install

Create the Secret in the target namespace or reuse the one supplied by your secret manager. Set `database.existingSecret` if it has another name. For a private GHCR image, set `imagePullSecrets` to the name of a registry Secret with access to the package.

```yaml
imagePullSecrets:
  - name: dockerconfigjson
ingress:
  enabled: true
  host: feedback.example.org
  className: traefik
  annotations:
    cert-manager.io/cluster-issuer: letsencrypt-issuer
  tls:
    enabled: true
    secretName: phpback-tls
```

Save these overrides as `values.yaml`. The base URL is derived from the Ingress unless you set `app.baseURL` explicitly. The install command also accepts the chart's release asset URL.

```sh
helm upgrade --install uservoice ./phpback-2.2.0.tgz \
  --namespace uservoice --values values.yaml --wait --timeout 5m
```

For a local check with Ingress disabled, set `app.baseURL` to `http://localhost:8080/` and use `kubectl -n uservoice port-forward service/uservoice 8080:80`.

## Existing Uservoice deployment

The chart accepts the original Secret keys and keeps the original Service, Ingress and Deployment naming when the Helm release is named `uservoice`. The upstream chart also manages site-specific ExternalSecrets and backup resources. If you already manage those resources in the same Helm release, keep them in the parent chart and use this package as its application subchart. This keeps those resources under their original Helm ownership. When using the subchart, put the application overrides under `phpback:`.

If the old pod kept uploads in an `emptyDir`, copy that content to the new writable claim before replacing the pod. Use the same database and table prefix when upgrading.
