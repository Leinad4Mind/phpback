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

The chart version matches the PHPBack release without the `v`. Chart `2.3.6` pins the multi-platform digest of image `v2.3.6`. Set `image.php.tag` explicitly to select a different image tag. Helm 3.8 or newer reads OCI charts without extra configuration; Helm 4 is supported. List the published versions on the [package page](https://github.com/Leinad4Mind/phpback/pkgs/container/charts%2Fphpback), then inspect one:

```sh
helm show chart oci://ghcr.io/leinad4mind/charts/phpback --version 2.3.6
helm show values oci://ghcr.io/leinad4mind/charts/phpback --version 2.3.6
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
  # Addresses of the Ingress proxy as seen by the pod: on k3s, the pod network.
  # Required with TLS at the Ingress: see "TLS terminated at the Ingress" below.
  trustedProxyCIDRs:
    - 10.42.0.0/16
```

Save these overrides as `values.yaml`. The base URL is derived from the Ingress unless you set `app.baseURL` explicitly. When it is HTTPS, the chart needs either `ingress.trustedProxyCIDRs` or TLS in the pod (`service.tls.existingSecret`) and refuses to install without one, because the pod would otherwise redirect every request to HTTPS in a loop. Install or upgrade straight from the registry:

```sh
helm upgrade --install uservoice oci://ghcr.io/leinad4mind/charts/phpback \
  --version 2.3.6 --namespace uservoice --create-namespace \
  --values values.yaml --wait --timeout 5m
```

The same command accepts the chart archive attached to each GitHub release, for example `./phpback-2.3.6.tgz`, instead of the `oci://` reference.

## HTTPS and private certificates

### TLS terminated at the Ingress

Set the ingress TLS secret to one that already exists, or add the annotations
for an existing cert-manager Issuer or ClusterIssuer so it can issue the
certificate. The same settings work with a public or a private CA.

```yaml
ingress:
  enabled: true
  host: feedback.example.org
  className: traefik
  annotations:
    cert-manager.io/cluster-issuer: internal-ca
  tls:
    enabled: true
    secretName: phpback-ingress-tls
  trustedProxyCIDRs:
    - 10.42.0.0/16
```

Set the CIDR to the addresses the Ingress proxy connects from, as seen by the
pod. On k3s, Traefik runs as a pod, so that is the cluster pod network,
`10.42.0.0/16` unless the cluster was created with another `--cluster-cidr`.
Other distributions use their own range: `kubectl get nodes -o
jsonpath='{.items[*].spec.podCIDR}'` lists each node's slice of it, and the
pod's Nginx access log shows the proxy address of every request. If the range
does not include the proxy, pages answer 503 with an explanation instead of
loading. Configure the Ingress controller to set `X-Forwarded-Proto` from the
original client connection.
PHPBack uses that protocol from the trusted proxies to send Secure cookies.
Clients using a private ingress certificate need its issuing CA in their own
trust store. [cert-manager Ingress](https://cert-manager.io/docs/usage/ingress/)

### TLS from the Ingress to the pod

Configure the Ingress to connect to the Service over HTTPS and verify the backend
certificate. Set the following values to make the pod's Nginx serve HTTPS using
a TLS Secret from its own namespace. You can have cert-manager create the Secret
using a `Certificate` and your existing internal CA issuer. Include the DNS name
used by the Ingress controller to verify the certificate in the certificate's
`dnsNames`.

```yaml
service:
  port: 443
  tls:
    existingSecret: phpback-backend-tls
  annotations:
    traefik.ingress.kubernetes.io/service.serversscheme: https
    traefik.ingress.kubernetes.io/service.serverstransport: uservoice-phpback-backend@kubernetescrd
```

For example, to issue the backend certificate from an existing cert-manager
ClusterIssuer in the same PKI, create this `Certificate` in the release namespace.

```yaml
apiVersion: cert-manager.io/v1
kind: Certificate
metadata:
  name: phpback-backend
  namespace: uservoice
spec:
  secretName: phpback-backend-tls
  dnsNames:
    - uservoice.uservoice.svc
  issuerRef:
    name: internal-ca
    kind: ClusterIssuer
    group: cert-manager.io
```

Restart or reload Nginx after the backend TLS Secret is renewed so that it
loads the new certificate. [cert-manager Certificate](https://cert-manager.io/docs/usage/certificate/)

This example references a Traefik `ServersTransport` named `phpback-backend` in the
`uservoice` namespace. With Traefik 3.4 or newer and the corresponding CRDs, the
transport can use a ConfigMap with `ca.crt` containing the root CA. Enable the
Kubernetes CRD provider and use the annotation syntax of your Traefik provider.

```yaml
apiVersion: traefik.io/v1alpha1
kind: ServersTransport
metadata:
  name: phpback-backend
  namespace: uservoice
spec:
  serverName: uservoice.uservoice.svc
  rootCAs:
    - configMap: cluster-ca-bundle
```

For Traefik versions using `rootCAsSecrets`, reference a separate CA-only Secret
there. The example uses the Service DNS name as the backend certificate's SAN.
Set the Ingress controller to redirect client HTTP to HTTPS.
[Traefik Ingress settings](https://doc.traefik.io/traefik/routing/providers/kubernetes-ingress/) · [Traefik CA configuration](https://doc.traefik.io/traefik/v3.6/migrate/v3/#serverstransport-ca-certificate-configuration)

### Private CAs for outgoing PHP requests

For internal HTTPS endpoints such as `phpbb.exchangeUrl`, supply a ConfigMap
from trust-manager or a separate CA-only Secret in the PHPBack namespace.
PHPBack adds the PEM bundle to the system roots used by PHP cURL and OpenSSL.
Restart the deployment after the bundle changes so the init container rebuilds
the combined trust store.

```yaml
app:
  trustedCA:
    configMapName: cluster-ca-bundle
    key: ca.crt
```

Use `secretName` in place of `configMapName` for a CA-only Secret. Keep the CA
bundle separate from the Secret that holds the backend private key.
[cert-manager trust guidance](https://cert-manager.io/docs/trust/)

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

## Use as a dependency

To deploy PHPBack as a subchart of your own chart, declare it in your `Chart.yaml`. The `repository` is the registry path without the chart name:

```yaml
dependencies:
  - name: phpback
    version: 2.3.6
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
