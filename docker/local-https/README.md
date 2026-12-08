# Local HTTPS proxy

The `local-https` Compose profile exposes `https://localhost/portico_test/`
on the local machine only, forwarding requests to the `slim` service. It does
not change application settings.

Add the following to `docker-compose.override.yml` in the repository root.
If the file already exists, merge the service and volume into its existing
`services` and `volumes` sections rather than duplicating those keys:

```yaml
services:
    local-https:
        image: caddy:2
        profiles: ["local-https"]
        ports:
            - "127.0.0.1:443:443"
        environment:
            PORTICO_PROXY_PREFIX: ${PORTICO_PROXY_PREFIX:-/portico_test}
            PORTICO_LEGACY_PREFIX: ${PORTICO_LEGACY_PREFIX:-/portico}
        volumes:
            - ./docker/local-https/Caddyfile:/etc/caddy/Caddyfile:ro
            - local_https_data:/data
        networks:
            - internal
        depends_on:
            - slim

    slim:
        ports: !reset []

volumes:
    local_https_data:
```

The override file is local and is not tracked by Git.

`ports: !reset []` removes the base file's published port 8088. Caddy can
still reach `slim:80` on the Docker network, but the application will not be
reachable from the host when the `local-https` profile is stopped. Recreate
`slim` when applying this change; an already-running container keeps its old
port mapping until recreated.

For local HTTP testing instead, replace `ports: !reset []` with:

```yaml
        ports: !override
            - "127.0.0.1:8088:80"
```

This still permits local access without Caddy or HTTPS. The `!override` tag
requires Docker Compose 2.24.4 or newer. Do not simply add the localhost
mapping to the base mapping: Compose merges port entries.

Create the local configuration if it does not already exist:

```sh
cp docker/local-https/Caddyfile.example docker/local-https/Caddyfile
```

The local Caddyfile is ignored by Git. The accompanying `.htaccess` blocks web
access when Apache is configured to honor it; verify equivalent protection if
using another web server. Do not put secrets in the Caddyfile.

Start the proxy and recreate `slim` to apply the port change:

```sh
docker compose --profile local-https up -d --force-recreate slim local-https
docker compose --profile local-https ps
```

Caddy generates a local CA and certificate, stored in the `local_https_data`
Docker volume. To avoid browser certificate warnings, export the CA certificate:

```sh
docker compose cp local-https:/data/caddy/pki/authorities/local/root.crt ./portico-local-ca.crt
```

Trust that certificate using your operating system or browser's certificate
settings. Do not share the private CA key or trust this CA on other machines.

Set `PORTICO_PROXY_PREFIX` before starting Compose to change the prefix; it must
begin with `/` and must not end with `/`. Recreate the proxy after changing it.
The proxy redirects URLs under the application's existing `/portico` prefix to
the public prefix, including form submissions. If the application's existing
prefix differs, set `PORTICO_LEGACY_PREFIX` to match it. Use `/` for an
application that generates root-relative URLs; this redirects **all** paths
outside the public prefix, so it is unsuitable when other applications share the
same hostname. Other legacy prefixes must begin with `/` and not end with `/`.

This only changes proxy routing, not application-generated URLs. A working
prefixed deployment also requires matching application public URL, authentication
callbacks, and potentially frontend configuration. In particular, existing
root-relative frontend URLs may still bypass the prefix. Existing SSO settings
are not modified by the proxy.

## Using an existing certificate

The certificate must cover the public hostname. A domain certificate normally
will not validate for `localhost`. Check its names with:

```sh
openssl x509 -in /etc/certificate/portico_nlsh_no_20261020.cer -noout -ext subjectAltName
```

The certificate and key must be PEM-formatted. The certificate file should
contain the server certificate followed by any required intermediate certificates.
The Caddy container must be able to read the private key; keep it private and
do not commit it to the repository.

Add these read-only mounts to the existing `local-https` service's `volumes` in
`docker-compose.override.yml`:

```yaml
            - /etc/certificate/portico_nlsh_no_20261020.cer:/certs/site.cer:ro
            - /etc/certificate/portico_nlsh_no_20261020.key:/certs/site.key:ro
```

In `Caddyfile`, replace `https://localhost` with the hostname covered by the
certificate, and replace `tls internal` with:

```caddyfile
tls /certs/site.cer /certs/site.key
```

Recreate the proxy to apply the mounts and configuration:

```sh
docker compose --profile local-https up -d --no-deps --force-recreate local-https
```

After renewing or replacing the certificate files, recreate the proxy again.
For access from other machines, change the proxy port mapping from
`127.0.0.1:443:443` to `443:443`, and configure DNS and firewall rules.
Configure the application's public URL and authentication callbacks for the
chosen hostname and prefix.
