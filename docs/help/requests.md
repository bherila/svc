---
title: Client requests
audience: [operator]
routes: [requests.workspace.index, requests.client.index, requests.show]
terms: []
---
A **request** is something a client asks you for: a proposal, a new feature, implementation work, support, or a question. Clients file requests from their portal, and you can log one for them from a client's Requests tab. Each request gets a reference such as REQ-0012.

## The inbox

**Requests** in the top bar lists every client's requests. A client's own **Requests** tab lists just theirs. The cards at the top count what is new, what is waiting on you, what is waiting on the client and what is in progress. The tabs below sort the same requests by who has to act next.

Narrow the list with the filters above it: client, kind, priority and who holds the request, or **Unassigned** for requests nobody holds yet. The counts and tabs follow the filters. **Clear filters** shows everything again.

## Working a request

A request moves through Submitted, Reviewing, Approved, In progress, Delivered and Closed. The buttons under **Next step** are only the moves that make sense from where the request is:

- **Ask the client** sends it back with a question. It waits on them until they reply, which puts it back in Reviewing.
- **Approve** agrees to do the work and asks where it goes (see below).
- **Decline** closes it with a reason the client sees.
- **Start**, **Deliver** and **Close** follow the work through. A finished request can be reopened.

**Assign** sets who on your team holds the request without opening the whole details form.

## Where the work goes

When you approve a request, choose the project the work belongs to. The dialog shows how that project's agreement bills the work: hours left on a retainer this month, an hourly rate, or a fixed fee. If the agreement would not pay for this work, it says so.

Choose **New engagement — send a proposal** when the work needs its own terms. List what you are offering: each item has a description, a quantity, a price and how it bills, so one proposal can hold a one-time build fee and monthly support. **Add item** adds another, and the form shows what the proposal comes to as you type, with a separate amount for each way it bills. You can also state an hourly rate, which starts as the [client's retainer rate](help:agreements) when there is one, and say how long the offer is valid. This starts a draft proposal from the request. The proposal's title and summary come from the request. The request's **Proposal** card shows what it comes to; send it from there and the request waits on the client. When the client accepts it, the request is approved and a project named after the proposal is created for the work, with the new agreement on it. A request that is already on a project stays there, and no project is created.

If the client declines the proposal, its valid-until date passes, or you **Withdraw** it from the card, the request goes back to Reviewing and you can draft another. The request's history says which happened, with the client's reason if they gave one. You can withdraw a draft too; the client never sees it.

## The conversation

Replies are shown to the client, and you can attach files to a reply. Turn on **Internal note** to write something only your team sees. **Edit details** changes the title, description, priority, deadline, budget, project or assignee while the request is open.

## Who is emailed

A new request, and a client's reply, is emailed to the person it is assigned to, or to your owners and admins while it is assigned to nobody. Your replies, your questions and the request's proposal are emailed to the contact who sent the request and to any other contact who has written in it. If your team logged the request, no contact is emailed until one of them replies. You are not emailed about what you do yourself, and internal notes are never emailed.

## Files

The **Files** card lists what has been attached to the request, with folders kept as they were uploaded. Images, PDFs, video, audio and plain text open in a viewer; anything else downloads.

Drop files or a whole folder onto the card, or use **Choose files** or **Choose a folder**. Large files upload in parts straight to storage, and the uploads tray shows each file's progress. You can keep working on the page while they finish.

If the page is reloaded or closed before a file has finished, the upload stops. For about two days the **Files** card lists it under **Unfinished uploads**, to you alone. Choose the same file again, or the same folder for everything in it, and it carries on: a large file sends only what is missing, and a small one is sent again. SVC first compares the file's name, its size and the part already sent, and refuses it if any of them differ. **Discard** removes what was sent. If you changed the file in the meantime, discard the unfinished upload and add the new version. Leave an upload that is still going in another window or on another device.

## Bringing in a subcontractor

When a request is on a [shared project](help:shared-projects), its **Subcontractors** card shows which partners can open it. Taking part in the project does not open its requests: an owner or admin chooses **Give access**, then the business, and either everyone there or one person.

The person, or the business's owners and admins, gets an email with a link. They see what was asked, the conversation and the files, and can reply and add files while the request is open. The client reads their replies with their name, as part of your team. They never see internal notes, internal files, the budget or a proposal.

**Remove…** ends that access at once. If you gave it both to a business and to someone there by name, remove both. It also ends when the partner leaves the shared project, or when the request moves to another project, and you would have to give it again. What they wrote stays on the request.

## Open in an agent

The **Open in an agent** card gives the request's reference to paste into an agent connected to SVC over MCP, such as Claude Code. The agent can then read the request, reply to it and download its files.
