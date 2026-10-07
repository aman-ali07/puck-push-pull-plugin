# Puck Push & Pull

**Puck Push & Pull** is an enterprise-grade multi-platform bidirectional Git synchronization engine for WordPress. Push and deploy themes and plugins across GitHub, GitLab, Bitbucket, Gitea, Azure DevOps, and AWS CodeCommit with zero command-line dependency.

Designed with the **Romeo Redirect Manager** & **Juliet Just Masks** aesthetic (Poppins typography, 52px rounded inputs, black focus rings, lifted action cards, and emerald toggle switches).

---

## Supported Git Platforms

1. **GitHub** (.com & GitHub Enterprise Server)
2. **GitLab** (.com & Self-Hosted CE/EE)
3. **Atlassian Bitbucket Cloud**
4. **Gitea & Forgejo**
5. **Codeberg.org**
6. **Microsoft Azure DevOps Repos**
7. **Amazon Web Services (AWS) CodeCommit**
8. **Generic Git CLI via SSH / Shell** (Fallback when `proc_open` is permitted)

---

## Core Capabilities

- **Bidirectional Synchronization**:
  - **Inbound (Pull / Deploy)**: Automatic continuous deployment triggered via Webhooks or core update transients with Synthetic Micro-Timestamp SemVer.
  - **Outbound (Push / Commit)**: Differential SHA-256 manifest scanner detecting additions, modifications, and deletions, committed via provider Git Data APIs.
- **AES-256-GCM Cryptographic Vault**: Personal Access Tokens and App Passwords encrypted at rest using keys derived from WordPress salts.
- **Safety First**: Pre-upgrade zip snapshot backups with automated fatal-error rollback guard on shutdown.
- **Folder Normalization**: Automatically resolves provider archive folder names (`repo-main-91fc8ac`) to match target theme/plugin slugs.
- **WP-CLI Suite**: Complete `wp puck` CLI commands for headless CI/CD automation.

---

## WP-CLI Usage

```bash
# Check sync status across all tracked repositories
wp puck status

# Pull and deploy latest commit from remote
wp puck pull harsh-trivedi

# Scan and inspect pending file differences
wp puck diff harsh-trivedi

# Commit and push local modifications to remote
wp puck push harsh-trivedi --message="Updated site editor templates"

# Test API credentials
wp puck test harsh-trivedi

# Roll back to previous backup snapshot
wp puck rollback harsh-trivedi

# View recent deployment and sync logs
wp puck logs --limit=20
```

---

## Author
Crafted by [Harsh Trivedi](https://harsh98trivedi.github.io/). Licensed under GPLv2 or later.
