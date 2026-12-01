# Part 3: Incident, unauthorised pool changes

Related: [PRD](PRD.md), [Code review](CODE-REVIEW.md).

It's 02:00 and we find out that the pool address on several customer miners was changed without the customers knowing. Every minute it stays like that, their earnings go to someone else.

I'm the senior developer on call, and a junior developer is with me. I won't try to do everything myself: I'll keep the risky steps (switching things off, restoring data) and give the junior clear, safe tasks, so we move faster and they learn how an incident is handled.

## First 60 minutes

**First 5 minutes: raise it.**
I tell the tech lead and the on-call manager straight away, even at 02:00. This touches customers' money, so it isn't something I decide alone. I open an incident channel and ask the junior to keep a timeline there: every action and the time we did it.

**Next 5 minutes: stop it getting worse.**
With the lead's OK, I turn off pool changes for everyone. Normal customers can't change their pool for some minutes, but until we know how this happened, nobody should be able to. Polling and the dashboard keep running.

**Save the evidence before we fix anything.**
I ask the junior to export the audit log, the API and login logs and the admin activity for the last few days, and I take a database snapshot. If we start fixing first, we may overwrite exactly what we need to understand the attack.

**Find exactly what changed, using the 01:00 backup.**
We have a database backup from 01:00, an hour before we noticed. I restore it into a separate database, never over the live one, and compare the `miners` table with live: every miner whose `pool_url` or `worker_name` differs is on the list. This catches all the changed miners, even ones changed outside the API (a script or a direct database edit), which the audit log alone would miss. I then check the list against the audit log: who made each change, from which IP, and at what time. The junior can write the comparison query, and I review it before we trust the result.

**Work out how they got in.**
The usual suspects are: one stolen customer account, many accounts with reused passwords, a stolen admin account, a bug like a missing ownership check, a leaked token, or someone with direct database access. The IPs, accounts and times from the audit log usually point to one of these quickly.

**Lock them out.**
Revoke the tokens and sessions of the affected accounts (or everyone's, if we still don't know the way in), lock suspicious accounts, block the IPs and rotate any secret that could be involved.

**Put the miners back.**
I set each miner back to its pool and worker from the 01:00 backup. Where the audit log shows a customer made a real change after 01:00, I keep the customer's value instead. Then I check the miners report the right pool again, and we note how long each customer mined for the wrong pool.

**At the hour mark: a short update.**
To the lead and support: what happened, how many customers, what's switched off, and when the next update comes.

## The following week

**Fix the real cause.** Close the actual hole (for example the missing ownership check from the [code review](CODE-REVIEW.md)) and write a blameless post-mortem with the timeline the junior kept.

**Look after the customers.** Support tells every affected customer which hours were affected, the company compensates the lost earnings, and the customers reset their passwords.

**Make a stolen login not enough.** A pool change needs a one-time code sent to the owner, and the owner gets an email after every change. A brand-new pool address could wait some minutes (for example 30) before it takes effect, so the owner has time to cancel it.

**Less power where it isn't needed.** Admins can't change pool addresses at all.

**Notice it in minutes next time.** Alert when the same new pool address appears on several customers' miners, or when many changes come from one IP or at odd hours.

**Prove it stays fixed.** Tests showing that another customer gets `404` and nothing changes. Also a short runbook (switch off pool changes, restore the backup on the side, compare, put the miners back) that the junior and I walk through together, so next time anyone on call can follow it.

Most of these protections are already in this project: owner-only changes, the emailed confirmation code, the audit log, rate limits and short-lived tokens.
