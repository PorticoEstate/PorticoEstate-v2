# Api

New Api based on [Slim framework](https://www.slimframework.com/)

## Instructions to run the code

Follow these steps to get started:

1. **Clone the code**
Use your preferred method to clone the repository to your local machine.

2. **Configure the database**
Update the database configuration settings as per your environment.

3. **Build the image**

Set the `INSTALL_XDEBUG` environment variable and build your Docker image:

```bash
export INSTALL_XDEBUG=true
export INSTALL_MSSQL=true
docker compose build
```

4. **Start the server**

Launch your containers in detached mode:

```bash
docker compose up -d
```

5. **Install required 3rd-party libraries**

First-time: Execute the following command to install dependencies inside the `portico_api` container:

```bash
docker exec -it -w /var/www/html portico_api composer update
```

6. **Access the API**
The API will be available at [http://localhost:8088/](http://localhost:8088/)

**Note:** Ensure the `xdebug.client_port` is set to `9003`.

### Build JasperReports 7

After rebuilding the `slim` image, `portico_api` checks for the JasperReports 7
runtime on startup and builds it with Maven if missing or if a previous build
failed. All reports use this v7 runtime. The build runs as the owner of the v7
directory, so that user must be able to write it. If the build fails, startup
continues with an error in the container logs; restart to retry. Existing
builds are not checked for source or dependency changes: rebuild manually
after an upgrade. Never rebuild while v7 reports are in use.

To install the updated image and start it:

```bash
docker compose build slim
docker compose up -d --force-recreate slim
```

For startup builds, HTTP proxy environment variables available inside the
container are detected and translated to temporary Maven proxy settings. In
this Compose setup, lowercase `http_proxy` and `https_proxy` can be supplied
as image build arguments before building `slim`. The proxy must be reachable
from the container. `no_proxy`/`NO_PROXY` supports hostnames, leading-dot
domains and wildcards; unsupported entries require an explicit settings file.

For custom Maven settings, including other proxy configurations, mount a
`settings.xml` read-only via a local Compose override:

```yaml
services:
  slim:
    environment:
      JASPER_MAVEN_SETTINGS: /run/secrets/jasper-maven-settings.xml
    volumes:
      - /absolute/path/to/settings.xml:/run/secrets/jasper-maven-settings.xml:ro
```

The checkout owner must be able to read the file. An explicit settings file
takes precedence over proxy environment detection. See the
[Maven proxy guide](https://maven.apache.org/guides/mini/guide-proxies.html).
Keep credentials out of the repository and avoid embedding them in image
build arguments.

To build manually without installing Java or Maven on the host, run one of
these commands from the repository root on Linux or WSL, with Docker running:

**Without a proxy:**

```bash
docker run --rm \
  --user "$(id -u):$(id -g)" \
  --env HOME=/tmp \
  --entrypoint mvn \
  --mount "type=bind,source=$(pwd),target=/workspace" \
  --workdir /workspace/src/modules/phpgwapi/inc/jasper/v7 \
  maven:3.9-eclipse-temurin-17 \
  -B -Duser.home=/tmp -Dmaven.repo.local=/tmp/m2 clean package
```

**With a proxy configured in `$HOME/.m2/settings.xml`:**

```bash
docker run --rm \
  --user "$(id -u):$(id -g)" \
  --env HOME=/tmp \
  --entrypoint mvn \
  --env http_proxy \
  --env https_proxy \
  --env HTTP_PROXY \
  --env HTTPS_PROXY \
  --mount "type=bind,source=$(pwd),target=/workspace" \
  --mount "type=bind,source=$HOME/.m2/settings.xml,target=/tmp/maven-settings.xml,readonly" \
  --workdir /workspace/src/modules/phpgwapi/inc/jasper/v7 \
  maven:3.9-eclipse-temurin-17 \
  -s /tmp/maven-settings.xml -B -Duser.home=/tmp -Dmaven.repo.local=/tmp/m2 clean package
```

Docker downloads the Maven image if needed; Maven downloads the dependencies.
`$(pwd)` must resolve to the repository root, not `/tmp` or another directory.
The build writes `src/modules/phpgwapi/inc/jasper/v7/target` to the checkout.
The Compose bind mount makes it available to `portico_api`, but the runtime is
not committed to Git. Build while v7 reports are not in use, and ensure the
build user can write the directory and `www-data` in `portico_api` can read it.
The Docker daemon must be able to access the checkout path.

See the [JasperReports 7 guide](src/modules/phpgwapi/inc/jasper/v7/README.md)
for testing, deployment, template path mappings and upgrade details.

For the proxy command, standard host proxy environment variables are passed
through and Maven uses the host settings file. Configure the proxy there as
described in the [Maven proxy guide](https://maven.apache.org/guides/mini/guide-proxies.html);
passing `http_proxy`/`https_proxy` alone is not enough for Maven. The settings
file must exist, and its proxy host must be reachable from the container (a
`localhost` proxy on the host is not the container's `localhost`). Keep proxy
credentials out of the repository. Both commands require Maven Central to be
reachable from the container, directly or through the configured proxy.

### Building behind a VPN or proxy in WSL

The `slim` build reads the lowercase `http_proxy` and `https_proxy` environment
variables. Export the proxy URL supplied by your organization before building:

```bash
export http_proxy=http://your-proxy-host:8080
export https_proxy="$http_proxy"
docker compose --progress=plain build slim
```

If proxy access works from WSL but `apt-get update` times out during the build,
compare Docker bridge and host networking. When only host networking works, use:

```bash
SLIM_BUILD_NETWORK=host docker compose --progress=plain build slim
```

This changes only the network used by `slim` build steps, not the running
containers. The default remains Docker's default build network. Host networking
works with Docker Engine running inside WSL; Docker Desktop requires host
networking support to be enabled (available in version 4.34 and later).
Pulling base images uses a separate network path, so a successful pull does not
verify connectivity inside build steps.


## A bit about the principles of the new API and how it is combined with existing code

For passkey requirements and reverse-proxy configuration, see
[the passkey guide](doc/passkeys.md).

All endpoints must be defined as a "route" and method (post, get, put, delete).

To handle existing code, a generic route has been created that handles everything as before:

```php
$app->get('/', StartPoint::class . ':run')->add(new SessionsMiddleware($app->getContainer()));
$app->post('/', StartPoint::class . ':run')->add(new SessionsMiddleware($app->getContainer()));
$app->get('/index.php', StartPoint::class . ':run')->add(new SessionsMiddleware($app->getContainer()));
$app->post('/index.php', StartPoint::class . ':run')->add(new SessionsMiddleware($app->getContainer()));
```

Example:
http://localhost/?menuaction=booking.uiapplication.index

It will first check for valid login and permissions, and then proceed to StartPoint::run().
This method has the same function as the old index.php in the original setup.

Not many new routes have been created, but there are principally three layers of security:

- Direct lookup without check/login for public data
- Lookup via a valid session
- Lookup via a valid session and assigned permission per entity/area/register

Example of public data returning JSON data:

    http://localhost/bookingfrontend/searchdataall
    http://localhost/bookingfrontend/lang

Example of data requiring login:

    http://localhost/booking/users
    http://localhost/booking/users/1

Login to API:

    http://localhost/login

Keep session "alive":

    http://localhost/refreshsession

Login to the full system as before:

    http://localhost/login_ui

Login to setup (rebuilt but looks the same as before):

    http://localhost/setup
    http://localhost/setup/
    (Two different ones, maybe not quite finished...)

In general, all routes are registered from a common method that traverses all ```src/modules/<module>/routes/Routes.php```.

## To update swagger documentation
```bash
docker exec -it -w /var/www/html portico_api php generate-swagger.php
```
Swagger documentation will be available at http://localhost/swagger

 **Note:** You need a valid session to access the Swagger documentation.