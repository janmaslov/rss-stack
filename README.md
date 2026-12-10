# RSS Curation

Turn the websites you follow into a reading list you can open in a browser or sync to NetNewsWire. You subscribe to a publication once and tell the reader what interests you. For example, you could keep reporting on game studios and skip shopping roundups. You can give a second reading list, such as **Important**, its own rules.

FreshRSS is the reader. It collects articles from publishers’ RSS feeds and keeps the originals in your subscriptions. Crawl4AI can open an article in a browser when the publisher supplies only a summary. A decision model runs on your computer and selects stories for your lists. You can read the same article in several lists without downloading the publisher’s page again.

## Install it on your computer

Docker runs the reader, browser and model for you. Docker Compose starts them together. You’ll need internet access for the first download and enough memory for the model and the browser to run together. The model download alone is **6.6 GB**. Allow additional disk space for Docker’s images and your articles. If you’re using Docker Desktop with a memory limit, **12 GB available to Docker** is a practical starting point for CPU mode.

1. Install and start Docker Desktop on Windows, macOS or Linux. On a Linux server, Docker Engine with the Compose plugin also works. [Docker installation guide](https://docs.docker.com/compose/install/)
2. Download the **ZIP** archive from this Forgejo repository and extract it. Open a terminal in the extracted folder containing `compose.local.yaml`. On Windows you can right-click the folder and choose **Open in Terminal**. To check that Docker is ready, type `docker compose version` and press Enter.
3. Start the reader with the command below. The first run builds the reader and downloads and verifies the model. Give it time to finish. Later starts reuse the download.

   ```sh
   docker compose -f compose.local.yaml up -d --build
   ```

   **Have an NVIDIA GPU configured for Docker?** You can use this command in step 3 and whenever you start or update the reader. It gives llama.cpp access to one GPU. It uses the same account, subscriptions and model files as the CPU command. Use the CPU command for other setups, including Docker Desktop on macOS. [Docker GPU setup](https://docs.docker.com/compose/how-tos/gpu-support/)

   ```sh
   docker compose -f compose.local.yaml -f compose.nvidia.yaml up -d --build
   ```

   On Linux, run `nvidia-smi` on the host after startup and look for `llama-server` using GPU memory to confirm acceleration.

4. Open **[FreshRSS on this computer](http://localhost:8080)**. Choose your language, continue past the system checks, and select **SQLite** for the database. Create a username and password and finish the wizard.
5. In the same terminal, run the command below once. It enables the two extensions for the account you just created, installs the starter reading rules and creates **Curated**. You can run it again safely. If you later create a second account, add its username at the end of the command.

   ```sh
   docker compose -f compose.local.yaml exec --user www-data freshrss php /opt/configure-reader.php
   ```

## Try your first subscription

Sign in to FreshRSS, choose **Subscription management → Add a feed**, and enter a publisher’s feed address. For example, `https://www.smashingmagazine.com/feed/` carries web development and design articles. Start with one publication so you can see how your rules work. You can also import the optional collection of 20 publications under **Subscription management → Import / export**. [Example subscription file](examples/subscriptions.opml)

Open the publisher in the sidebar to see its articles. Open **Reading lists → Curated** to see the selections after refresh. An empty list can mean none of the stories matched. An ordinary publisher subscription, its category and **All articles** still contain the originals. The reader checks for feeds due for refresh every 15 minutes while Docker is running.

| What you want to change | Where to do it in FreshRSS |
| --- | --- |
| Change what goes into Curated | Open **Settings → Extensions → LLM Classification** and edit **User prompt**. Write one `Keep:` or `Skip:` line per rule above the article separator. Keep the separator and placeholders in place. A matching Skip takes priority. |
| Create an Important list or another subscription | In the same extension, open **Custom feeds**, give the list a name and reading rules, select its sources, preview the results, then save and enable it. **Shared rules** accepts exclusions that apply to every classified list. |
| Retrieve full text from a publisher | Under **Settings → Extensions → RSS Curation**, find the subscription, select **Retrieve full text**, and save. The initial import uses the feed text. New or revised articles can then use the public webpage. |
| Keep every post from a favourite blog in Curated | Choose **Always include** for the subscription or its category in **RSS Curation**. |
| Correct a selection | Apply the **Include** or **Exclude** label to the original in FreshRSS. Include adds it to Curated. Exclude removes it from all reading lists on refresh. |

Rule edits affect new or revised stories. The custom-feed preview can test a draft against up to five stored articles. For an example of the rule format, see the [starter prompt](install/starting-prompt.txt).

## Read in NetNewsWire

You can use FreshRSS for setup and do your daily reading in another app. In FreshRSS, enable API access under **Administration → Authentication**, then set an **API password** under **Settings → Profile**. In NetNewsWire, add a **FreshRSS** account using your username, that API password and the address below. Sync the account. Curated and your enabled custom feeds appear as subscriptions under **Reading lists**. [FreshRSS reader API guide](https://freshrss.github.io/FreshRSS/en/users/06_Mobile_access.html)

```text
http://localhost:8080/api/greader.php
```

That address works on the computer running Docker. For a phone or another computer, use the HTTPS address provided by the person hosting the service, followed by `/api/greader.php`. For readers that take ordinary RSS URLs, FreshRSS can share a list under **Settings → User queries**. Anyone with a private share link can read that list.

## Stop, update or troubleshoot

- **Stop reading for a while.** Run `docker compose -f compose.local.yaml stop`. Articles, settings and the downloaded model live in Docker volumes and survive a stop or container replacement. Use your step 3 command to start again.
- **Update.** Back up the reader volume, download the updated project from Forgejo, and repeat step 3 from the new folder. Both install commands use the same Compose project name to find your data. [Backup and maintenance instructions](docs/maintenance.md)
- **The page won’t open.** Check `docker compose -f compose.local.yaml ps -a`. The `prepare` service should finish with exit code 0. See `docker compose -f compose.local.yaml logs --tail 30 prepare llama crawl4ai` for download, memory or startup errors. If port 8080 is already in use, create a file named `.env` beside `compose.local.yaml` containing `FRESHRSS_PORT=8081`, repeat step 3 and use port 8081 in your browser and reader.
- **A story is missing.** Open the publisher subscription, switch to all articles, and look for the story there. The search `#rss-curation-failed-crawl OR #rss-curation-failed-classification` finds articles whose retrieval or decision failed. You can label one **Include** to read it in Curated.

## Hosting options

The desktop install opens the reader only on your computer. For a shared server, the repository also includes a Compose Manager Plus setup with persistent host directories and a reverse-proxy option. The Dockerfile builds FreshRSS with the extensions and decision adapter. Compose runs Crawl4AI and llama.cpp from their own images so each can use its upstream runtime. [Server setup and compatibility tests](docs/maintenance.md)

PikaPods offers its catalogue version of FreshRSS. Its hosted FreshRSS install supports extensions through SFTP. This project also needs a browser service and a model server, so the complete installation here uses a host that runs Docker Compose. [FreshRSS on PikaPods](https://help.pikapods.com/apps/freshrss) · [PikaPods app policy](https://help.pikapods.com/faq/apps)
