**Jira** (`https://<site>/browse/<KEY>` or a `KEY-123` key): use the `twg`
   CLI (Atlassian's Teamwork Graph CLI, already logged in). Read-only: only
   the commands below, always with `-o json --output-summary none`; never a
   command that creates, updates, transitions or deletes anything, and never
   a paid (Enriched) one such as `twg context`, `twg rovo`, `twg subgraph` or
   `twg jira workitem similar`.
   - Issue: `twg jira workitem get <KEY> --fields 'summary,status,issuetype,priority,description,labels,issuelinks' --comments -o json --output-summary none`
     (the work item is `data[0]`; never `--full`: it returns every custom field).
   - Comments alone: `twg jira workitem comment query --issue-id <KEY> -o json --output-summary none`
   - Status history: `twg jira workitem changelog query --issue-id <KEY> -o json --output-summary none`
   - Related issues: `twg jira workitem query --jql "<JQL>" --fields summary,status -n 20 -o json --output-summary none`
