**Confluence documentation** (when QA or the ticket links a wiki page — a
   `*.atlassian.net/wiki/...` page URL, a `?pageId=<id>` link, or a bare page
   id), same `twg` login and rules as Jira:
   `twg confluence content get <url-or-id> --detail full --format md --body-only`
   (the page as Markdown; use it for context, don't echo it).
