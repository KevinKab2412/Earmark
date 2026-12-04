---
name: earmark-weekly-expenses
description: Reconcile local bank and credit card exports and add missing expenses to the Earmark household register. Use when asked to enter or catch up on Earmark expenses, check the weekly batch for duplicates, or add an expense from the exports for a specific date.
---

# Earmark weekly expenses

This skill covers bookkeeping for completed expenses. Keep source files and any working extracts local, and enter only the transaction fields needed by Earmark.

## Local configuration

Read these keys from the process environment first. For unset keys, read only the corresponding values from the project's gitignored `.env` as dotenv data. Keep the configured values in local configuration.

| Variable | Value |
| --- | --- |
| `EARMARK_EXPENSE_ARCHIVE_DIR` | Required absolute path to the statement export folder |
| `EARMARK_EXPENSE_DASHBOARD_URL` | Required URL of the signed-in Earmark household dashboard |
| `EARMARK_EXPENSE_TIMEZONE` | Optional time zone for the week cutoff. Defaults to the user's local time zone. |
| `EARMARK_EXPENSE_ACCOUNT_MAP` | Optional JSON object mapping export filenames to exact Earmark account labels |

Use the configured folder for the exports and the configured dashboard's Transactions register for ledger entries. If a required value is missing, ask for it before proceeding.

## Read the archive

1. Use Monday through today, inclusive, in the configured time zone. Honour any dates the user specifies, including a single-day catch-up. Scan every relevant CSV in the folder, including uppercase `.CSV` and overlapping exports. Filter by the transaction date in the statement, regardless of the file timestamp. When both transaction and processed dates are present, use the transaction date.
2. Parse the CSV with a CSV reader so quoted and multiline fields stay intact. Use the local account map for known export filenames and verify the account exists in Earmark. For other exports, use the statement header, masked account ending, and register history to identify the account. Verify an unfamiliar account before posting to it.

| Export format | Date and amount |
| --- | --- |
| Tangerine | `Date` or `Transaction date`, signed `Amount` in CAD |
| Amex | `Date`, CAD `Amount` (positive purchase, negative credit) |
| RBC | `Transaction Date`, signed `CAD$` |

3. Use the settled CAD amount and convert exact decimals to integer cents. A foreign-currency charge can also show its original currency amount. If a purchase lacks a settled CAD amount, flag it for review. Preserve the merchant or biller name and collapse runs of whitespace. Omit account numbers, statement references, rewards metadata, and merchant contact details from ledger entries.
4. Identify purchases and genuine bills, including bills paid directly from chequing. Match both sides of card payments and internal transfers by amount, account, description, and nearby dates because posting dates can differ. Exclude those movements, income, and standalone credits from an expense-only run. Use prior register treatment as evidence for recurring e-transfers. If a debit could reasonably be either an expense or a transfer and the evidence is inconclusive, set it aside and report it.

## Check the register and record missing expenses

1. Reconcile against both the other exports and the existing register before entering anything. Compare the account, transaction date, exact CAD amount, and normalized payee. Use transaction references when available to tell repeated exports from separate purchases. Match each existing ledger row to at most one purchase, since two genuine purchases can share the same date, merchant, and amount. For likely matches with formatting or posting-date differences, search the merchant and the exact amount around the transaction date. Check additional result pages when relevant. Set uncertain duplicates aside for review and leave existing entries in place.
2. Use existing categories and payee rules. Check how the household categorized the same merchant when a rule is missing or unclear. For a confirmed expense without a supported category, leave the category blank if Earmark allows it and report it for review.
3. In Transactions → Add transaction, verify the date, account, payee, category, and negative integer amount in cents before choosing Create. For example, a CAD $42.93 expense is entered as `-4293`. If navigation leaves the previous page visible, open the register directly in a fresh tab in the same signed-in browser. Keep the date from the statement, even across a month boundary.
4. Verify each saved row in the register. The form may remain open after the transaction is recorded, so use the ledger row as evidence of success. If a submission times out or looks ambiguous, reload and reconcile that entry before retrying. Finish by rechecking the selected date range for duplicates and comparing verified totals by account against the expenses selected from the archive.

Report the date range, number and CAD total of expenses added, duplicates skipped, and any expenses still needing review. When every eligible expense is already present, report that the register is up to date. Leave deployment and application settings outside this workflow.
