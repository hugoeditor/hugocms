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
