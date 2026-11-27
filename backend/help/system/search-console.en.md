---
title: "Connecting Search Console"
summary: "HugoCMS reads Google Search Console through a service account. This page explains how to create the service account, store it and assign a property to a website."
see_also: []
---

## Overview

The connection uses a Google **service account**. A service account is a
technical account with its own email address and a key; it signs in without a
browser. HugoCMS gets **read-only access** — nothing is changed in Search
Console.

The setup has three parts:

1. Create a service account in Google Cloud and generate a key file.
2. Store the key file in HugoCMS (once for the whole installation).
3. Add the service account as a user in Search Console and assign the property
   of the website (per website).

Requirements: a valid Pro licence, a configured Hugo project and the PHP
extension **OpenSSL** on the server.

## 1. Create the service account

1. Open the [Google Cloud Console](https://console.cloud.google.com/) and
   select or create a project.
2. Under **APIs & Services → Library**, find the **Google Search Console API**
   and **enable** it. Without this step Google rejects every request.
3. Under **IAM & Admin → Service Accounts**, create a service account. The name
   is up to you; it needs no roles in the cloud project.
4. Open the service account, choose the **Keys** tab and create a file in
   **JSON** format via **Add key → Create new key**. The browser downloads it.

The key file is a secret: whoever holds it can sign in as the service account.
Do not leave it lying around after storing it.

## 2. Store the key file

1. Open **Change configuration** in HugoCMS and jump to the **Search Console**
   section.
2. Open the downloaded JSON file in a text editor and paste its **entire
   content** into the field.
3. Save.

HugoCMS takes only the service account address and the private key from the
file and stores both in `hugocms.ini` (`[services]`, `gsc_client_email` and
`gsc_private_key`). The private key is not displayed afterwards. An empty field
leaves it unchanged, a new key file replaces it.

The **system status** shows whether the sign-in works: use the **Check**
button in the “Credentials” section.

## 3. Assign the property

The service account only sees properties where it has been added as a user.

1. Open [Google Search Console](https://search.google.com/search-console) and
   select the property of the website.
2. Add a user under **Settings → Users and permissions**.
3. Enter the service account address (it ends in `.iam.gserviceaccount.com`).
   The **Restricted** permission is enough.
4. In HugoCMS, open the **SEO check**, choose the **Search Console** tab and
   assign the property. If a property matches the website address, it is
   preselected.

An administrator makes the assignment, because the selection shows all
properties of the service account. It is stored in the configuration of the
website (`[search_console] property`).

## Domain and URL-prefix properties

Search Console knows two kinds of properties:

- **Domain** (`sc-domain:example.com`) covers all subdomains and protocols.
  Prefer it when available.
- **URL prefix** (`https://www.example.com/`) covers only addresses that start
  exactly like that.

## AI tasks from the opportunity lists

If the AI assistant is set up, the entries of the opportunity lists carry a
button that gives the assistant a task for exactly this entry:

- **Weak click-through rate** — the assistant reworks only title and
  description; the body of the page stays unchanged.
- **Declining clicks** — the assistant looks for outdated statements and thin
  sections and updates them. What it cannot know for certain (prices, dates) it
  does not change but lists for checking.
- **Queries just short of the first page** — for each query the list names the
  page shown most often for it. The assistant expands this page for the query.
  Only this one file is written; useful links from other pages are named as
  suggestions.
- **Several pages for the same query** — the stethoscope starts an
  examination: the assistant reads the pages involved and recommends
  separating their focus, merging them or changing nothing. It writes nothing.
  You can then ask it in the same conversation to carry out the proposal.

The assistant's configured write mode applies. If it finds no sensible
approach, it writes nothing and says why. The button is greyed out when no
source file can be found for the address.

## Handling tasks in the background

Next to the magic wand there is a button with a clock: it does not start the
assistant at once but queues the task for the background run of the content
improvement. Each opportunity list also offers "Queue all for the background
run".

- The run handles the tasks under the same rules as the rest of the content
  improvement: time window, daily amount and pause apply jointly.
- The result is stored as a draft in the approval queue or is scheduled in
  automatic mode.
- The run works with the data current at that time. If the reason no longer
  exists (the click-through rate is fine by now, the page is indexed), the
  task is dropped without an AI call.
- Several tasks for one file are handled in one pass.
- If the assistant finds nothing to do, the task counts as done.

Queued pages appear in the content quality list under "to improve", marked
with the reason. The separation proposal and the pure explanations
(stethoscope) cannot be queued — they only yield a text and remain immediate
tasks.

## Indexing

The "Indexing" sub-tab shows which pages of the website are in Google's index
and why the others are missing. Google's own "Page indexing" report is not
available through the API; HugoCMS therefore inspects the addresses of its own
sitemap one by one and groups them by reason.

- **Requirement:** the website has been built and contains a sitemap.
- **Start inspection:** HugoCMS inspects the addresses in small batches while
  the view is open. You can stop at any time; the next start resumes there.
- **What is inspected:** first pages without impressions that were never
  inspected, then pages that are not indexed and whose result is older than
  14 days. Pages with impressions count as indexed without inspection; tick
  "also inspect pages with impressions" to include them.
- **Quota:** Google allows 2,000 inspections per day and property. When it is
  exhausted the run stops; the results remain stored.

If the AI assistant is set up, every row that is not indexed carries a button.
The magic wand lets the assistant find the cause and fix it in the source
file — for "noindex", a different canonical address, "Soft 404" and "crawled,
not indexed". The stethoscope explains for all other reasons (robots.txt, 404,
server error, redirect, access, not crawled yet) where the cause lies and
changes nothing.

The overview only knows the addresses of your own sitemap. Addresses Google
found by itself (old paths, variants with parameters) are shown only in the
report in Search Console.

## Content gaps

In the dialog "Queries of this page" and in the expanded Search Console line
above the editor, queries are marked "not in text" when at least one of their
words does not occur in the text of the page. Google shows the page for them,
but the page probably does not answer the query.

The comparison is deliberately rough: it checks words, not meaning. It does
not recognise a paraphrase in the text, and it only considers queries with at
least 10 impressions in 28 days (correspondingly more for longer periods).

With "Close content gaps with AI" the assistant classifies each of these
queries: if it fits the topic of the page and the answer is missing, it adds a
section or a short question-and-answer passage. If it does not fit, it writes
nothing for it and names it as a possible topic for a page of its own.

## Common errors

- **“The Search Console API is not enabled …”** — step 2 under “Create the
  service account” is missing. After enabling it, Google may need a few
  minutes to apply the change.
- **The list of properties is empty** — the service account has not been added
  as a user to any property yet.
- **A property is shown as “Unverified”** — the property is not verified in
  Search Console; it cannot be assigned.
- **“Google rejected the sign-in of the service account”** — the key was
  deleted in Google Cloud, the service account is disabled, or the server
  clock is far off.
