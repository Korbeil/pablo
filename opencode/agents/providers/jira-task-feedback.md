**Jira**: use the `twg` CLI (Atlassian's Teamwork Graph CLI, already logged
   in). Read-only: only the commands below, always with
   `-o json --output-summary none`; never a command that creates, updates,
   transitions or deletes anything, and never a paid (Enriched) one such as
   `twg context`, `twg rovo`, `twg subgraph` or `twg jira workitem similar`.
   QA feedback lives in the comments.
   - Comments: `twg jira workitem comment query --issue-id <KEY> --order-by=-created -o json --output-summary none`
     (`data` is a list with `author`, `created`/`updated` and an ADF `body`).
   - Issue: `twg jira workitem get <KEY> --fields 'summary,status,issuetype,priority,description,labels,issuelinks' -o json --output-summary none`
     (the work item is `data[0]`; never `--full`: it returns every custom field).
   - Status history (when it went back to QA): `twg jira workitem changelog query --issue-id <KEY> -o json --output-summary none`
   - Related issues: `twg jira workitem query --jql "<JQL>" --fields summary,status -n 20 -o json --output-summary none`
