# Release Notes

The notes of a GitHub release have two readers:

- **The users of the site** read them in "What's new", in the avatar menu of every site. They want to know what changed on the pages they use.
- **Who runs the server** reads them on GitHub, before publishing the release and after the deploy.

There is one text for both. The site hides the parts for the second reader, and finds them by the title of their section. Follow the format below, or a user reads server commands.

## Format

```markdown
# v2.19.0: Release notes on the site

- The avatar menu of every site has a new entry, **"What's new"**.

> [!IMPORTANT]
> Publishing this release deploys it. It has no migrations and no new settings: nothing to do before or after the deploy.

## Before publishing

- `sudo apt install something`, needed by the new page.

---

## Every site ([#300](https://github.com/Valdi1111/WebsiteValdi/pull/300))

- **"What's new"** lists the changes of the last versions, the current one first.

## Internal

- New cache pool `core.release_notes.cache`.

## After the deploy

- Run `php bin/console some:command --env=prod` once.

**Full Changelog**: https://github.com/Valdi1111/WebsiteValdi/compare/v2.18.0...v2.19.0
```

| Part | On the site | Content |
| --- | --- | --- |
| `# vX.Y.Z: Title` | Title of the version | Always the first line. The title names the main change, in a few words. |
| List under the title | Shown | One to four points: what changes for a user. |
| `> [!IMPORTANT]` box | Hidden | What the deploy does: migrations, and whether something is to do by hand. |
| `## Before publishing` | Hidden | Steps to do on the server first. Leave it out when there are none. |
| `## <Area>` | Shown | One section for each site or area (Books, Anime, Games, Tables...), with the links to its pull requests. |
| `## Internal` | Hidden | Everything a user does not notice: packages, workers, logs, migrations, settings, documentation, refactoring. Use `###` for its parts. |
| `## After the deploy` | Hidden | Steps to do on the server after it. Leave it out when there are none. |
| `**Full Changelog**` | Hidden | The link that compares the two versions. |

The three titles of the hidden sections must be written exactly like this. A section with any other title is shown, for example "Before or after publishing" or "Migrations".

## Rules

- In the parts that are shown, write for a user who cannot see the server or the code:
    - name the page and the button as they are written on the screen;
    - leave out commands, environment variables, classes, routes and tables of the database.
- When a change has a part for the users and a part for the server, split it: the change goes in its area, the step or the detail goes in a hidden section.
- When only some users see a change, say which ones, for example "(admins)".
- Write what the user can do now, or what behaves differently. The cause of a bug goes in "Internal", if it is useful.
- Follow the section "Writing" of [`AGENTS.md`](../AGENTS.md): plain English, no emoji.
- The site converts the Markdown by itself, with fewer features than GitHub:
    - write whole links: `[#300](https://github.com/Valdi1111/WebsiteValdi/pull/300)`, because `#300` alone is not a link there;
    - no other boxes (`> [!NOTE]`, `> [!TIP]`): only `> [!IMPORTANT]` is known, and it is hidden;
    - no HTML: it is shown as text;
    - no tables in the parts that are shown: they do not fit on a phone.
- The notes are public, like the repository: no passwords, addresses of servers or personal data.

## Publishing

Publishing a release deploys it to production (`.github/workflows/deploy.yml`). Publish only when the person you work for asks for it, and after the CI of `main` succeeded.

```bash
gh release create vX.Y.Z --target <sha of main> --title "Release vX.Y.Z" --notes-file <file>
```

## Correcting published notes

An edited release is not deployed again:

```bash
gh release edit vX.Y.Z --notes-file <file>
```

The site reads the notes from GitHub once for each version. To show the correction before the next release, run this on the server:

```bash
php bin/console cache:pool:clear core.release_notes.cache --env=prod
```

## How the site reads them

- `AppVersion` takes the version from the tag of the checked out code (`git describe`) when the container is built, which every deploy does.
- `ReleaseNotesProvider` asks GitHub for the last 30 releases, without a token, and leaves out the ones newer than the site: a release is on GitHub before its deploy ends.
- `ReleaseNotesRenderer` hides the parts above and makes the HTML. Change this document together with that class.
