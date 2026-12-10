# Operating RSS Curation

## Back up the desktop install

The local Compose project stores accounts, articles, rules and reader state in the `rss-curation-local_reader` volume. The other two volumes hold a replaceable model download and the key shared by FreshRSS and Crawl4AI. The key is generated on a fresh installation. An OPML export contains your subscriptions and categories. A reader-volume backup also preserves your articles, settings and read state.

To take a consistent snapshot, stop the reader while archiving its data. From the project folder, use a new filename for each backup. The temporary container writes a compressed archive, which `docker cp` copies to your computer.

```sh
docker compose -f compose.local.yaml stop freshrss
docker compose -f compose.local.yaml run --name rss-curation-backup --no-deps --entrypoint tar freshrss -czf /tmp/reader.tar.gz -C /var/www/FreshRSS/data .
docker cp rss-curation-backup:/tmp/reader.tar.gz ./reader-backup.tar.gz
docker rm -v rss-curation-backup
docker compose -f compose.local.yaml start freshrss
```

Keep the archive private. To restore it on a **fresh installation with an empty reader volume**, place the archive in the project folder and use the commands below before starting the web wizard. Use the CPU or GPU start command from the README afterward. Your existing login and reading lists come back with the archive.

```sh
docker compose -f compose.local.yaml build freshrss
docker compose -f compose.local.yaml run --rm --no-deps --volume "./reader-backup.tar.gz:/tmp/reader.tar.gz:ro" --entrypoint tar freshrss -xzf /tmp/reader.tar.gz -C /var/www/FreshRSS/data
```

## Unraid and Compose Manager Plus

The [server manifest](../compose.yaml) runs three upstream images and mounts the PHP code from a host checkout. Its `latest` and `server-cuda` tags are intended for operators who manage updates. The [portable manifest](../compose.local.yaml) uses release tags and packages the extensions in the reader image at build time.

1. Place the checkout on the Compose host. In the project environment, set `RSS_PROJECT_DIR` to its absolute path, `RSS_APPDATA` to your persistent data directory and `CRAWL4AI_API_TOKEN` to a random secret. The server manifest requires NVIDIA container support.
2. Put the linked GGUF file in `$RSS_APPDATA/models/`, keeping its filename. The download revision and SHA-256 checksum are also in the portable manifest. [D3 Flash model file](https://huggingface.co/ggml-org/vllm-d3-flash-GGUF/blob/1307737011b75c2d1f389243484296d9d6c54a4f/vllm-d3-flash-Q4_K_M.gguf)
3. Assemble the classifier and install the locked Readability dependency from the checkout on the host. The classifier builder uses Bash, Git, GNU tar and GNU coreutils.

   ```sh
   bash classifier-fork/build.sh
   docker run --rm -v "$PWD/xExtension-RssCuration:/app" -w /app composer:2 install --no-dev --no-scripts --no-plugins --prefer-dist
   ```

4. Import the server manifest into Compose Manager Plus and start the project. Choose a backend `FRESHRSS_BIND` and `FRESHRSS_PORT` reachable from your HTTPS reverse proxy. Only the reader publishes a port. For a new account, finish the FreshRSS web installer, then run the setup helper inside its container. With the same server manifest and project environment loaded, the Compose commands are as follows.

   ```sh
   docker compose cp install/configure-reader.php freshrss:/tmp/configure-reader.php
   docker compose cp install/starting-prompt.txt freshrss:/tmp/starting-prompt.txt
   docker compose exec --user www-data freshrss php /tmp/configure-reader.php
   ```

5. Set the FreshRSS base URL to your public HTTPS origin for external links. Back up `$RSS_APPDATA/freshrss`, your project files and its environment. After updates, refresh one ordinary subscription and one with full-text retrieval, then sync your reader. [FreshRSS guide to using Caddy](https://freshrss.github.io/FreshRSS/en/admins/Caddy.html)

## How the components fit together

FreshRSS imports articles through its standard feed workflow. **RSS Curation** runs before the classifier. For subscriptions with full-text retrieval enabled, it sends the public URL to Crawl4AI's browser, extracts the article using FiveFilters Readability and sanitizes it using FreshRSS. If processing fails, the publisher entry remains available. [RSS Curation extension](../xExtension-RssCuration/extension.php)

**LLM Classification** fills in the account's rules with the article. A PHP endpoint on Apache's loopback interface translates that request into one yes/no question per applicable rule. It sends the questions together to llama.cpp's native decision endpoint. Set `CURATION_LOG_SCORES=1` in the reader container's environment to see per-rule probabilities in its log. The model runs locally. [Decision adapter](../decision-adapter/decision.php) · [Decision API](https://huggingface.co/blog/ggml-org/decision-models-in-llamacpp)

The classifier fork saves each list as a FreshRSS query and exposes its matches as a subscription under **Reading lists**. Publisher entries and list entries have separate IDs. Individual read/unread changes propagate among linked entries. NetNewsWire's batch item updates propagate too. A reader that marks an entire stream read with the Google Reader API's `mark-all-as-read` affects only that stream. If a list entry is withdrawn, its bookmark is preserved on the publisher original. [Reader integration](../classifier-fork/additions/CurationSubscriptions.php)

## Check an upstream update

The classifier fork keeps its upstream commit in `classifier-fork/upstream-revision`, integration edits in one patch, and new code in `classifier-fork/additions/`. The build retrieves that commit, applies the patch and includes upstream's license. To try a new revision, assemble it in a **new directory** so the running version remains available. Install the locked dependencies as in the server setup first.

```sh
bash classifier-fork/build.sh
bash classifier-fork/build.sh --repo /path/to/FreshRSS-Extensions --revision origin/main --output "$PWD/.build/candidate"
LLM_BASELINE_DIR="$PWD/.build/xExtension-LlmClassification" LLM_EXTENSION_DIR="$PWD/.build/candidate" bash tests/check-freshrss.sh freshrss/freshrss:1.31.0
```

To check just a FreshRSS update, run `bash tests/check-freshrss.sh freshrss/freshrss:VERSION` with the candidate tag in place of `VERSION`. Set `CONTAINER_ENGINE=podman` to use Podman. The disposable test uses fixture articles and decisions to check extraction, classification, manual labels, reader subscriptions, the settings UI and compatibility with existing account data. A live refresh checks the real browser and model. [Compatibility suite](../tests/check-freshrss.sh)

After a successful classifier update, record the full commit in the pin file and rebuild the portable reader. On a server with mounted extensions, select the new directory through `LLM_EXTENSION_DIR` and recreate FreshRSS. Keep the previous directory until the reader checks pass.
