# RSS curation for Xen

FreshRSS stores articles in SQLite and syncs publisher and custom subscriptions to NetNewsWire. A small FreshRSS extension retrieves full text for selected subscriptions using Crawl4AI and Readability. The LLM Classification extension sends the reader's rules to a PHP adapter, which calls D3 Flash through llama.cpp. The adapter uses FreshRSS's Apache process on loopback. Xen runs the three upstream images as the **rss-curation** project in Compose Manager Plus. [Design and test results](curation_design.md)

## Xen deployment

Open **rss-curation** in Compose Manager Plus to manage and update the stack. The WebUI link uses `https://freshrss.xen.maslov.io`. The reverse proxy upstream is `http://192.168.1.9:8787`. Only FreshRSS publishes a host port. The project has autostart enabled.

The Compose file is at `/mnt/user/appdata/rss-curation/stack/compose.yaml`. FreshRSS stores the database and settings under `/mnt/user/appdata/rss-curation/freshrss`. The reading account is `reader`. NetNewsWire accounts connected to FreshRSS receive Curated and enabled custom subscriptions under **Reading lists**. Private RSS links in **Settings → User queries** are also available for standalone readers. Treat those links as passwords.

**Important** is also enabled for `reader`. Copy its private link from **Settings → User queries → Important** and edit its rules under **Extensions → LLM Classification → Custom feeds**. It starts with new or revised articles from subscriptions that apply reading rules.

Xen runs the stock `freshrss/freshrss` image. Compose mounts the assembled PHP extension from `stack/.build/xExtension-LlmClassification` read-only. The pre-fork reader data, original classifier, stack and Compose Manager project are archived under `/mnt/user/appdata/rss-curation/backups/pre-classifier-fork-20261206T212627Z/`, alongside the original manifest and the archive checksum. Restoring that manifest and recreating only FreshRSS switches the reader back to the retained upstream extension.

Xen’s reading subscriptions were deployed from commit `d85a6e2`. The cold backup immediately before cutover is `/mnt/user/appdata/rss-curation/backups/pre-reader-lists-20261206T224411Z/freshrss-stack.tar.gz`, with `SHA256SUMS` beside it. It contains the FreshRSS data, stack and Compose Manager project. The archive supports a point-in-time restore of both code and account data. Save newer reader activity before using it for recovery.

## How one article reaches the reader

1. **FreshRSS fetches the subscription’s RSS or Atom feed.** The feed supplies the article identity, title, link and initial body. FreshRSS runs its `EntryBeforeInsert` hook when it imports a new or revised story. Extensions can change that entry before FreshRSS saves it. [FreshRSS extension hooks](https://freshrss.github.io/FreshRSS/en/developers/03_Backend/05_Extensions.html)
2. **RSS Curation runs first, at priority −10.** The **Retrieve full text** switch belongs to the subscription under **Extensions → RSS Curation**. When enabled, our extension posts the article link to Crawl4AI’s `/crawl` endpoint. Crawl4AI runs a browser and returns rendered HTML. In the FreshRSS container, FiveFilters Readability extracts the article and FreshRSS sanitizes it. The extension retains the original feed body when substituting a reading copy. It also marks the entry for classification or automatic inclusion according to the feed and category settings. [Extension implementation](xExtension-RssCuration/extension.php)
3. **LLM Classification runs the Curated rules at priority 0.** Its FreshRSS search filter selects the entries marked for classification. It fills in the user’s prompt with the feed name, title and up to 4,000 characters of article text. Its configured Chat Completions URL points to a PHP endpoint on FreshRSS’s loopback interface. [Upstream classifier](https://github.com/FreshRSS/Extensions/tree/b7185834c086fc558665aa4911b08992aa8cbb74/xExtension-LlmClassification)
4. **The decision adapter translates that HTTP call.** FreshRSS’s existing Apache server handles `127.0.0.1:8189/v1/chat/completions`. The PHP handler turns each applicable Keep or Skip line into a yes/no question and sends the article and questions to llama.cpp at `/v1/systemone`. It returns one tag in the chat response format the upstream extension expects. The model and browser each run in their own upstream container. [PHP handler](decision-adapter/decision.php) · [Apache listener](decision-adapter/apache.conf) · [llama.cpp decision API](https://huggingface.co/blog/ggml-org/decision-models-in-llamacpp)
5. **FreshRSS stores and publishes the result.** The upstream extension applies the decision tag. RSS Curation runs again at priority +10 to flag missing decisions and restore the publisher hash, so a later refresh can recognize an unchanged entry. FreshRSS stores the entry in SQLite. Its native **Curated** saved query serves the RSS feed and honors the manual **Include** and **Exclude** labels. [Publication settings](#publish-to-netnewswire)

Compose mounts RSS Curation, the decision adapter and the assembled LLM Classification fork into the stock FreshRSS image. The fork keeps the upstream extension directory name so FreshRSS can use the reading account’s existing classifier settings. [Compose mounts](compose.yaml)

## Prepare the stack

1. Set `RSS_PROJECT_DIR` to the absolute path of this project and `RSS_APPDATA` to the persistent data directory in Compose Manager Plus. Choose a random `CRAWL4AI_API_TOKEN` in the project environment. The operator will publish FreshRSS at the root of a dedicated HTTPS subdomain through the existing reverse proxy. Set `FRESHRSS_BIND` and `FRESHRSS_PORT` to a backend address reachable by that proxy. The default binding is loopback. Crawl4AI and llama.cpp communicate over the private Compose network. For the first import, add the line `CRON_MIN=` to the project environment so that scheduled refreshes wait while you configure subscriptions. [FreshRSS Docker settings](https://github.com/FreshRSS/FreshRSS/blob/1.31.0/Docker/README.md#cron-job-to-automatically-refresh-feeds)
2. Download the tested D3 Flash Q4_K_M file into `$RSS_APPDATA/models/`. The model service uses one NVIDIA GPU and one inference slot. [Model download](https://huggingface.co/ggml-org/vllm-d3-flash-GGUF/blob/1307737011b75c2d1f389243484296d9d6c54a4f/vllm-d3-flash-Q4_K_M.gguf)
3. From the project directory on the Compose host, build the classifier before starting FreshRSS. The builder uses Bash, Git, GNU tar and GNU coreutils. It fetches the pinned FreshRSS/Extensions commit, applies `classifier-fork/integration.patch` relative to the extension root, and copies the contents of `classifier-fork/additions/` into that root. The package includes the upstream repository’s `LICENSE` and records the resolved commit in `.rss-curation-upstream-revision`. [Upstream pin](classifier-fork/upstream-revision)

   ```sh
   ./classifier-fork/build.sh
   ```

   For an offline build, run `./classifier-fork/build.sh --repo "$RSS_APPDATA/Extensions"` with an existing Git checkout containing the pinned extension and license objects. The builder reads committed files regardless of the checkout’s working tree. Compose mounts the ignored `.build/xExtension-LlmClassification/` directory read-only by default. An existing installation can retain its previous classifier when adopting this Compose file by setting `LLM_EXTENSION_DIR` to its absolute extension directory before recreating FreshRSS.

4. From the project directory, install the locked PHP dependencies for Readability.

   ```sh
   docker run --rm -v "$PWD/xExtension-RssCuration:/app" -w /app composer:2 install --no-dev --no-plugins --no-scripts --prefer-dist
   ```

5. Start [compose.yaml](compose.yaml), complete the FreshRSS installer with SQLite, and enable API access under **Administration → Authentication**. Enable **RSS Curation** and **LLM Classification** for the reading user. In **LLM Classification**, apply the following settings before the initial feed refresh. The saved prompt is editable inside FreshRSS.

   | Setting | Value |
   | --- | --- |
   | API URL | `http://127.0.0.1:8189/v1` |
   | API key | Leave empty |
   | Model | `d3-flash` |
   | User prompt | Copy the starting prompt from the [editable rules](curation_design.md#steering-decisions) |
   | Max content length | 4000 characters of article text for classification. FreshRSS retains the complete reading copy. |
   | Timeout | 40 seconds |
   | Enable tagging | On |
   | Tag prefix | `rss-curation-decision-` |
   | Allowed tags | `include` and `exclude`, on separate lines |
   | Search filter | `#rss-curation-classify` |

## Subscriptions

Import [subscriptions.opml](subscriptions.opml) in FreshRSS. It adds all 20 subscriptions in five editable subject categories. FreshRSS also supplies its own **FreshRSS releases** subscription under **Uncategorized** on a standard installation.

On a fresh account, the starting choices below take 12 saves under **Extensions → RSS Curation**. Set the **Personal blogs** category to **Always include**. Set the **VideoCardz** subscription to **Always include**. Enable **Retrieve full text** for Josh Comeau and the nine publications in the last table row, saving each subscription with **Use category default** selected. The other subscriptions already have their intended defaults.

Once the settings are in place, remove the `CRON_MIN=` line and apply the stack in Compose Manager Plus. The default schedule checks for feeds due for refresh every 15 minutes. You can also refresh immediately in FreshRSS.

For individual subscriptions added later, use FreshRSS’s standard **Add feed** form. The first batch arrives immediately with native RSS text and inherits the selected category’s reading rules. New categories apply reading rules by default. Enabling **Retrieve full text** afterward applies to new or revised stories on subsequent refreshes.

Suggested starting choices from the feed trial follow. Adjust each publication independently as its feeds change.

| Subscriptions | Retrieve full text | Reading rules |
| --- | --- | --- |
| jama.me, arslan.io, Hypercritical, Marco.org | Off | Personal blogs category set to Always include |
| Josh Comeau | On | Inherit Personal blogs |
| Game Informer, Siliconera, Stratechery, Smashing Magazine, Daring Fireball | Off | Apply |
| VideoCardz | Off | Always include the publisher’s RSS summary |
| Wccftech, Game Developer, GamesIndustry.biz, heise, CSS-Tricks, LTT Labs, Hacker News, SRF, 20 Minuten | On | Apply |

All 20 source feeds have returned entries in local tests. VideoCardz publishes a summary feed at `/rss-feed`. Enable Always include for this subscription to read the native summaries and open the publisher’s links for the full articles. [Publisher’s RSS guidance](https://videocardz.com/pixel/amd-deploys-war-room-to-monitor-our-website-for-leaks) [VideoCardz terms](https://videocardz.com/terms-of-use)

Daring Fireball retains its native commentary. Stratechery uses the public feed body. Hacker News uses the linked article when available. Publisher access restrictions can limit full-text retrieval.

Game Informer uses the full RSS feed so announcements filed as previews and historical features can qualify. All classified publications use the same five reading rules, including the rules for gameplay coverage, factual release catalogs and articles that repeat sales claims. [Editable reading rules and feed comparisons](curation_design.md#steering-decisions)

## Publish to NetNewsWire

Connect NetNewsWire using its **FreshRSS** account type, with the Reader API endpoint `https://freshrss.xen.maslov.io/api/greader.php`, your username and your API password. On sync, the account receives **Curated** and each enabled custom feed in **Reading lists**. The classifier editor creates and renames these subscriptions. Disabling or deleting a list withdraws it from the account. Re-enabling it recreates its subscription from the stored selections.

After a publisher refresh, the extension evaluates the saved queries against stored entries. Each selected article gets a reader entry linked to the publisher ID. Shared lists reuse the stored body and decision. A matching article can appear multiple times in All Unread. NetNewsWire’s individual and batch read/unread actions propagate across the linked entries at sync. Readers that use the separate Google Reader `mark-all-as-read` command update only the targeted stream.

Manual **Include** and **Exclude** on an original take effect in the subscriptions at the next refresh. Applying either label to a copy forwards it to its publisher original at refresh. Exclude withdraws all matching copies from the server. A starred copy transfers its bookmark to the existing publisher original when withdrawn, including on list retirement. Previously downloaded items can remain in a client’s local archive.

### Standalone RSS links

**Curated** uses the reading account’s main rules. To add **Important** as a second subscription, open **Extensions → LLM Classification → Custom feeds**, preview its rules against stored articles, and save it. Each output has its own private RSS URL. [Curated and Important workflow](curation_design.md)

Create FreshRSS labels named **Include** and **Exclude**. In the main view, select all articles including read ones, run this search, and bookmark it as **Curated**.

```text
(!label:"Exclude" #rss-curation-always) OR (!label:"Exclude" #rss-curation-classify #rss-curation-decision-include) OR (!label:"Exclude" label:"Include")
```

Set the FreshRSS base URL to the dedicated HTTPS origin. For example, with `rss.example.org` standing in for the actual hostname, the command is `docker compose exec --user www-data freshrss php cli/reconfigure.php --base-url https://rss.example.org`. Enable RSS sharing for **Curated** under **Settings → User queries**. Check that the private URL begins with `https://rss.example.org/api/query.php` on your actual hostname. The link contains a subscription token and can be used by NetNewsWire away from home.

Append `&nb=100` to the link when subscribing in NetNewsWire. This requests the most recent 100 matching stories and lets you keep your preferred page size in the FreshRSS interface. A larger window helps a reader catch up after a busy feed refresh. [FreshRSS shared-query parameters](https://freshrss.github.io/FreshRSS/en/users/user_queries.html#additional-parameters-for-shared-user-queries)

**Include** makes an individual story eligible for the shared feed at its original position. To find an older inclusion outside the feed window, open the **Include** label in FreshRSS. **Exclude** takes precedence when both labels are present. Removing the labels restores the automatic decision. Editing the reading rules affects future classifications. A publisher revision can trigger a new classification of an existing story.

To review your selection in FreshRSS, open **All articles**, show both read and unread stories, and search for `search:Curated`. Searching for `!search:Curated` shows the other stored articles, including automatic exclusions and processing failures. You can apply **Include** or **Exclude** from either view.

An external reader can keep a story it already downloaded. In the Newsboat test, marking a story **Exclude** removed it from FreshRSS’s shared feed, and a new subscriber never received it. The existing subscriber kept its cached copy. Marking an eligible older story **Include** delivered it on the existing subscriber’s next refresh.

Search for `#rss-curation-failed-crawl OR #rss-curation-failed-classification` to see individual failures. FreshRSS retains the available reading copy, including the last successful extraction on a failed revision at the same URL. Feed retrieval failures appear in the feed status and logs. To see the model's per-rule choices and probabilities, set `CURATION_LOG_SCORES=1` and recreate the reader. Those diagnostics go to the FreshRSS container log.

If the rules and article exceed the model’s input limit, the adapter logs the size and FreshRSS holds that article for review. Shortening the rules or lowering **Max content length** applies to future classifications. You can label the held article **Include** to publish its full reading copy.

## Updates and backups

Back up the FreshRSS data directory, the project, and its environment to preserve articles, processing settings, labels and the shared feed URL. The starter OPML contains the subscriptions and their categories. The FreshRSS data directory holds the per-publication retrieval settings, reading preferences and manual decisions.

Compose Manager Plus can pull updates for all three services using their configured tags. Crawl4AI publishes stable releases as `latest`. On 6 December 2026 its Linux amd64 image matched the tested `0.9.6` image. The classifier pin, fork sources and Composer lock are separately versioned. After an update, refresh a full-text subscription and a native subscription, then check their stories in the shared RSS feed. [Crawl4AI image tags](https://docs.crawl4ai.com/core/self-hosting/#docker-hub-versioning-explained)

### Update the classifier fork

Choose the upstream commit in a local FreshRSS/Extensions repository. From this project, build it alongside the current package and run the FreshRSS compatibility check against that exact directory. This example uses the local repository’s `origin/main` ref.

```sh
upstream=/path/to/FreshRSS-Extensions
revision=$(git -C "$upstream" rev-parse --verify 'origin/main^{commit}')
candidate="$PWD/.build/candidates/$revision/xExtension-LlmClassification"
./classifier-fork/build.sh --repo "$upstream" --revision "$revision" --output "$candidate" &&
  LLM_BASELINE_DIR="$PWD/.build/xExtension-LlmClassification" LLM_EXTENSION_DIR="$candidate" \
    bash tests/check-freshrss.sh freshrss/freshrss:latest
```

Set `LLM_BASELINE_DIR` to the current classifier directory to rehearse the switch on a populated test account. For an installation using the original upstream checkout, use `$RSS_APPDATA/Extensions/xExtension-LlmClassification` as the baseline.

Rerunning the same build verifies the existing directory and leaves it untouched. A different or locally edited output requires a fresh `--output` path. Use a new candidate directory when changing the patch or additions against the same upstream commit. If the patch fails, review the upstream changes, update the patch against the extension root (for example, `a/extension.php` and `b/extension.php`), and rerun the build and compatibility check.

After the candidate passes, record its full commit in `classifier-fork/upstream-revision` for future installs. Build the tested package on the Compose host with the same fork sources. Set the project environment’s `LLM_EXTENSION_DIR` to that package’s absolute path and recreate FreshRSS. Keep the previous directory and its environment setting until the shared-feed check passes. To roll back the classifier, select the previous directory and recreate FreshRSS.

### Check a FreshRSS update locally

With the locked Composer dependencies installed, point the runner at the assembled classifier you intend to deploy. From this project, pull the candidate Apache image and run the check against it.

```sh
docker pull freshrss/freshrss:latest
LLM_EXTENSION_DIR="$PWD/.build/xExtension-LlmClassification" bash tests/check-freshrss.sh freshrss/freshrss:latest
```

You can pass a release tag or image digest to test a specific build. Set `CONTAINER_ENGINE=podman` to use Podman. The runner copies the extensions and adapter into a disposable container with a fresh SQLite database and loopback networking only. It removes the test container and its anonymous volumes on exit.

The runner uses deterministic HTTP fixtures for the browser and model. It checks all four processing modes, full-text markup and captions, publisher revisions, and the shared RSS response after manual labels. With a separate baseline directory, it switches the classifier on a populated account and checks the existing entries, reader state, labels, settings and private Curated feed. A live feed refresh remains the check for changes to Crawl4AI, llama.cpp or publisher pages. [Test runner](tests/check-freshrss.sh)

The custom-feed tests check independent Curated and Important decisions, overlapping articles fetched once, and failures isolated to the affected output. They verify preview against stored articles, source selection, manual Include and Exclude, and private URL behavior across rename, token rotation, disable, re-enable and deletion. An HTTP test signs in, creates and renames a feed through the editor, and finds it on FreshRSS’s Queries page. [Custom-feed checks](tests/multi-output.php) · [Editor form check](tests/editor-http.php)
