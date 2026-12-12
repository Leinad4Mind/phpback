# PHPBack Helm chart

The chart reuses the Nginx and PHP-FPM pod layout from the [Uservoice chart](https://github.com/Ru13en/goldtuganime/tree/main/helms/uservoice) and the existing [PHPBack production Dockerfile](../../docs/deploy-example/Dockerfile.php). The release image contains the compiled frontend and production PHP libraries.

## Database and storage

Use an existing MySQL or MariaDB database. The chart reads the existing `uservoice-secrets` Secret in the release namespace. It expects `DB_HOST`, `DB_NAME`, `DB_USER` and `DB_PASSWORD`. The image also accepts `DB_PORT`, `DB_PREFIX`, `DB_DRIVER`, `DB_PCONNECT`, `DB_DEBUG`, `DB_CHAR_SET`, `DB_COLLAT`, `DB_SWAP_PRE` and `DB_STRICTON`. The legacy `mysqli` spelling and prefixes such as `voice_` work with the same Secret. Explicit CodeIgniter environment variables take precedence.

The chart runs migrations and seeds missing defaults before enabling traffic. For a new database, open `/install` once to create the founder account. Existing sites keep their administrator accounts. Set `database.migrate: false` if you run migrations separately.

The chart persists `writable/`, including uploads, cache, logs, debug toolbar files and sessions. The default claim is `<release>-writable` and uses the cluster's default storage class. Set `persistence.storageClass` to select another class or `persistence.existingClaim` to mount a claim you already manage. Use `persistence.subPath` if `writable/` is a subdirectory on that claim. The generated PVC is retained when the chart is uninstalled.

## Chart registry

Each release publishes the chart to the GitHub Container Registry as an OCI artifact, next to the release image:

| Package | Reference |
|---|---|
| Chart | `oci://ghcr.io/leinad4mind/charts/phpback` |
| Image | `ghcr.io/leinad4mind/phpback:v<version>` |

The chart version matches the PHPBack release without the `v`. Chart `2.3.1` pins the multi-platform digest of image `v2.3.1`. Set `image.php.tag` explicitly to select a different image tag. Helm 3.8 or newer reads OCI charts without extra configuration; Helm 4 is supported. List the published versions on the [package page](https://github.com/Leinad4Mind/phpback/pkgs/container/charts%2Fphpback), then inspect one:

```sh
helm show chart oci://ghcr.io/leinad4mind/charts/phpback --version 2.3.1
helm show values oci://ghcr.io/leinad4mind/charts/phpback --version 2.3.1
```

If the packages are private, log in first with a GitHub token that has `read:packages`:

```sh
echo "$GITHUB_TOKEN" | helm registry login ghcr.io --username <github-user> --password-stdin
```

## Install

Create the Secret in the target namespace or reuse the one supplied by your secret manager. Set `database.existingSecret` if it has another name. For a private GHCR image, set `imagePullSecrets` to the name of a registry Secret with access to the package.

On a fresh site, generate a random token with
`php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"` and give the installer access
to it through `installation.existingSecret`. The Secret key is
`PHPBACK_SETUP_TOKEN`. Enter the token at `/install` to create the first
administrator, then remove the setup Secret reference from the values.

## phpBB sign-in

Enable the [PHPBack extension on the forum](../../integrations/phpbb/README.md) and create a Kubernetes Secret with the same `PHPBACK_SSO_CLIENT_SECRET` key. Set the forum callback to the PHPBack base URL followed by `/auth/phpbb/callback`.

```yaml
phpbb:
  enabled: true
  forumUrl: https://forum.example.org
  existingSecret: phpback-forum-sso
```

Set `phpbb.exchangeUrl` if the PHPBack pod uses a separate HTTPS endpoint for the code exchange. The default uses the public forum's `/app.php/phpback/exchange` route.

When upgrading a deployment with existing forum links, set `phpbb.expectedBoardId` to the installation ID read from the original forum. [Upgrade instructions](../../integrations/phpbb/README.md)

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

Save these overrides as `values.yaml`. The base URL is derived from the Ingress unless you set `app.baseURL` explicitly. Install or upgrade straight from the registry:

```sh
helm upgrade --install uservoice oci://ghcr.io/leinad4mind/charts/phpback \
  --version 2.3.1 --namespace uservoice --create-namespace \
  --values values.yaml --wait --timeout 5m
```

The same command accepts the chart archive attached to each GitHub release, for example `./phpback-2.3.1.tgz`, instead of the `oci://` reference.

## Use as a dependency

To deploy PHPBack as a subchart of your own chart, declare it in your `Chart.yaml`. The `repository` is the registry path without the chart name:

```yaml
dependencies:
  - name: phpback
    version: 2.3.1
    repository: oci://ghcr.io/leinad4mind/charts
```

Then download it into `charts/` and keep the generated `Chart.lock` with your chart:

```sh
helm dependency update ./my-chart
```

Put the PHPBack overrides under the `phpback:` key of your chart's `values.yaml`:

```yaml
phpback:
  database:
    existingSecret: uservoice-secrets
  ingress:
    enabled: true
    host: feedback.example.org
```

To follow patch releases automatically, use a range such as `version: ~2.3.0` and run `helm dependency update` again to pick up a new one. Argo CD and Flux read the same OCI reference: point the source at `ghcr.io/leinad4mind/charts` with OCI enabled and use chart `phpback`.

For a local check with Ingress disabled, set `app.baseURL` to `http://localhost:8080/` and use `kubectl -n uservoice port-forward service/uservoice 8080:80`.

## Existing Uservoice deployment

The chart accepts the original Secret keys and keeps the original Service, Ingress and Deployment naming when the Helm release is named `uservoice`. The upstream chart also manages site-specific ExternalSecrets and backup resources. If you already manage those resources in the same Helm release, keep them in the parent chart and use this package as its application subchart. This keeps those resources under their original Helm ownership. When using the subchart, put the application overrides under `phpback:`.

If the old pod kept uploads in an `emptyDir`, copy that content to the new writable claim before replacing the pod. Use the same database and table prefix when upgrading.

## Publishing (maintainers)

The `Distribution packages` workflow first publishes the multi-platform image and commits its digest to `helm/v<version>`. It then checks out that commit, lints the chart and verifies that the migration job and PHP-FPM deployment both use the digest. It publishes the OCI chart to `oci://ghcr.io/leinad4mind/charts` and attaches the same archive to the GitHub release. A version that is already in the registry is never replaced.

To retry a release, run the workflow from the Actions tab with **Run workflow** and the tag. It reuses the existing image. Select **Build the image if the specified tag has no image yet** if a previous run stopped before publishing it. For tags whose charts predate digest support, first backport the digest support to a branch named `helm/<tag>` based on that tag.

The workflow uses the repository's GitHub token to associate the chart with PHPBack. Helm also sets `org.opencontainers.image.source` from the first `sources` entry in `Chart.yaml`. For the first publication, open the [chart package](https://github.com/Leinad4Mind/phpback/pkgs/container/charts%2Fphpback), then choose **Package settings → Change visibility → Public**. GitHub creates GHCR packages with private visibility, including packages linked to a public repository.
