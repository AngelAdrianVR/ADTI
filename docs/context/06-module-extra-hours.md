# 06 — Extra Hours Approval Module

---

## Business Purpose

A multi-level approval workflow for overtime (horas extra). When the payroll system detects extra hours, the workflow initializes and routes the record through configurable approval levels. Each level has designated approvers. Costs per extra hour are configurable by day of week, range type (weekday/weekend/specific), and optionally per specific user.

---

## Key Files

| File | Role |
|------|------|
| `app/Services/ExtraHourApprovalService.php` | **Core state machine**: initialize, decide, bulkDecide, revert, canAct, reconcileOrphans, resetInFlightForPayroll |
| `app/Services/ExtraHourPendingQuery.php` | **Single source of truth** of "pending for me": `pendingQuery`, `orphanQuery`, `summaryFor`, `summaryForPayroll`, `evaluateIncidence` |
| `app/Console/Commands/AuditExtraHourStates.php` | Read-only inventory of inconsistent approval states (`extra-hours:audit-states`) |
| `app/Console/Commands/ReconcileExtraHourStates.php` | Non-destructive repair, dry-run by default (`extra-hours:reconcile --apply`) |
| `app/Console/Commands/RecalculateHolidayExtraTime.php` | Recalculates worked-holiday extra time with the full-span rule, dry-run by default (`payroll:recalculate-holiday-extra {payroll?} --apply --details`) |
| `app/Http/Controllers/PayrollExtraHoursController.php` | UI for cost config, approval groups/levels, decide actions (JSON errors for AJAX) |
| `app/Models/ExtraHourCost.php` | Cost configuration per payroll/day/user |
| `app/Models/ExtraHourApprovalGroup.php` | Group of employees sharing an approval chain |
| `app/Models/ExtraHourApprovalLevel.php` | Approval level within a group (1, 2, 3...) |
| `app/Models/ExtraHourApprovalDecision.php` | Individual approval/rejection record (`approval_level_id` is NOT NULL) |
| `app/Models/PayrollUser.php` | Contains desnormalized `extra_hour_status` and `current_approval_level_id` |
| `resources/js/Pages/Payroll/Show.vue` | Payroll detail — hosts `ExtraTimeManagementModal` |
| `resources/js/Pages/Payroll/Partials/ExtraTimeManagementModal.vue` | Main modal for extra time approval, composes filters + records + actions |
| `resources/js/Components/MyComponents/Payroll/ExtraTimeUnifiedView.vue` | Renders grouped records, approval flow visualization, action buttons, and the *"Sólo días en mi turno"* filter |
| `resources/js/Composables/payroll/useExtraTimeActions.js` | `approveSingle`, `rejectSingle`, `approveEmployee`, `rejectEmployee` |
| `resources/js/Composables/payroll/useExtraTimeRecords.js` | Computed: `unifiedRecords`, `groupedUnifiedRecords`, `editableRecords` |
| `resources/js/Composables/payroll/useExtraTimeFilters.js` | Department, comment, project, date range filters |
| `resources/js/Composables/payroll/useApprovalHierarchy.js` | `getActionPermission()` — determines if current user can act on a record |

---

## Workflow State Machine

```
                    ┌──────────┐
                    │   none   │  (no extra hours detected)
                    └──────────┘
                         │
                         │ extra_hours > 0 OR extra_minutes > 0
                         ▼
              ┌──────────────────────┐
              │      pending         │
              │ current_approval_    │
              │ level_id = Level 1   │
              └──────┬───────────────┘
                     │
          ┌──────────┼──────────┐
          │          │          │
          ▼          ▼          ▼
    ┌──────────┐ ┌──────────┐ ┌──────────┐
    │ Level 1  │ │ Level 1  │ │ Level 1  │
    │ approve  │ │ reject   │ │ approve  │
    └────┬─────┘ └────┬─────┘ └────┬─────┘
         │            │            │
         │            ▼            │ (has Level 2?)
         │     ┌──────────┐        │
         │     │ rejected │        ├── Yes → Level 2 pending
         │     └──────────┘        │
         │                         ├── No  → ┌──────────┐
         │                         │         │ approved │
         │                         │         └──────────┘
         │                         │
         │              ┌──────────┘
         │              ▼
         │    (continues through all levels)
         │              │
         │    ┌─────────┴─────────┐
         │    │                   │
         │    ▼                   ▼
         │  Level N         Level N
         │  approve         reject
         │    │               │
         │    ▼               ▼
         │  ┌──────────┐   ┌──────────┐
         │  │ approved │   │ rejected │
         │  └──────────┘   └──────────┘
         │
         └── (any level reject → immediate global rejection)
```

**Key rules:**
- A rejection at ANY level immediately terminates the workflow as globally **rejected**.
- Approval at a level advances to the next level. Approval at the last level → globally **approved**.
- **No group for the employee → "sin flujo de autorización" (orphan day)**: the record keeps `extra_hour_status = 'pending'` with `current_approval_level_id = NULL`. It is **NOT** decidable (no "direct mode" anymore), it does **not** count in any indicator, and the modal shows it separately as *"sin flujo de autorización"*. `decide()` rejects these records unless the employee actually has a group in that catorcena (in which case it rescues them to level 1 first).
- **Canonical pending rule** (single source of truth = `ExtraHourPendingQuery`): a day counts as *pending for me* only if it has extra time, is `pending`, has a **non-null** `current_approval_level_id`, that level has me as approver, the employee belongs to the level's group, **all previous levels of that group are already approved** (`scopePreviousLevelsApproved()` — the same condition `decide()` enforces with *"El nivel anterior aún no ha sido aprobado"*), and nobody has decided yet at that level. Badge (`HandleInertiaRequests`), KPI cards (`PayrollController@getUserProcessedInfo` → `extraTimeSummary`), per-incidence flags (`incidence.approval`) and the modal's `actionableCount` all use this same rule, so all numbers match.
- **Approver scope vs. `employees_in_charge`**: approving extra time does **not** require the employee to be in the approver's *"Empleados a cargo"* list. `PayrollController::approverEmployeeIds()` adds the employees of every group where the user is an approver at **any** level, so a 2nd/3rd-level approver sees (and can decide) their group's days even when they cannot open the employee's catorcena. `ExtraHourApprovalService::decide()` only checks: I am an approver of the **current** level, the employee still belongs to that level's group, and the previous level is approved.
- **Modal filter "Sólo días en mi turno"** (`ExtraTimeUnifiedView.vue`): visible switch next to the *"N días en tu turno para aprobar/rechazar"* label, **on by default** when there are actionable days. It narrows the list to the days the user can approve/reject right now (the same `can_act && !alreadyDecided` predicate used by the counters) and drops collaborators with nothing actionable; turning it off shows every collaborator/day in scope. The header counters stay canonical (they are not recomputed by the filter).
- **Modal employee scope** (`ExtraTimeManagementModal.vue`): the client-side scope is the **union** of the approver's groups' employees + the authenticated user's `employees_in_charge` + the user themself (the backend already scopes the payload), so the modal never hides a collaborator the server did return.
- **Forward-only workflow**: `initializeWorkflow()` never rewinds an in-flight record (it used to reset any `pending` record to level 1 on every punch recalculation). Rescuing orphans is explicit: `extra-hours:reconcile` or `ExtraHourApprovalService::reconcileOrphans()`.
- **Worked holidays are paid in full**: when the day is a `Holiday`, the whole worked span minus `break_minutes` becomes extra time (`PayrollUser::computeExtraMinutes()`), and the rule wins over the weekend/normal-weekday rules. Already approved/rejected days are **not** exempt: `payroll:recalculate-holiday-extra --apply` recomputes them and, when the day is `approved`, rewrites `approved_extra_hours` / `approved_extra_minutes` to the new value (the decision history is preserved and each change is logged as `Festivo trabajado recalculado`). Stale `proposed_extra_*` values are cleared so the approver decides over the corrected amount. Dry-run is the default; the HTTP wrapper is `/holiday-extra-recalc` and requires `&confirm=SI` together with `apply=1`.
- **Holiday cost rate**: a weekday holiday is costed with the **weekday** rate of `extra_hour_costs` (`range_type = 'weekday'`), because the cost lookup is by day of week. A dedicated `holiday` range type is separate, still-pending work.

---

## Main Endpoints

### Configuration
| Route | Action |
|-------|--------|
| `GET /payrolls/{payroll}/extra-hours-config` | `PayrollExtraHoursController@config` — View/configure costs and approval groups |
| `POST /payrolls/{payroll}/extra-hours-costs` | Save cost configuration |
| `POST /payrolls/{payroll}/extra-hours-groups` | Save approval groups with levels and approvers |
| `POST /payrolls/{payroll}/extra-hours-copy` | Copy configuration from previous payroll |
| `POST /payrolls/{payroll}/extra-hours-copy-next` | Copy configuration from next payroll |

### Decision Actions
| Route | Action |
|-------|--------|
| `POST /payrolls/{payroll}/extra-hours-decide` | Single approval/rejection decision. Returns JSON `{success: true}` for AJAX requests, or `{error: "..."}` with HTTP 422 on failure. For Inertia requests, redirects with flash message. |
| `POST /payrolls/{payroll}/extra-hours-decide-bulk` | Bulk approve/reject multiple records |
| `DELETE /payrolls/extra-hours-revert` | Revert an approver's last decision |

### Quick Actions (on PayrollUserController)
| Route | Action |
|-------|--------|
| `PUT /payroll-users/approve-extra-time` | Direct approve (bypasses multi-level if in direct mode) |
| `PUT /payroll-users/revert-extra-time` | Revert approval |
| `PUT /payroll-users/reject-extra-time` | Reject extra time |
| `GET /payroll-users/recalculate-extra-time` | Trigger recalculation + workflow re-initialization |

---

## Core Service: `ExtraHourApprovalService`

### `initializeWorkflow(PayrollUser)`
Called automatically from `PayrollUser::calculateExtraTime()` and BioTime import. Sets `extra_hour_status`:
- `'none'` if no extra time
- `'pending'` + `current_approval_level_id` = first level of user's group
- `'pending'` + `current_approval_level_id` = null if no group (direct mode)

Skips re-initialization if status is already `'approved'` or `'rejected'`.

### `decide(PayrollUser, User approver, string status, array data)`
- Uses `DB::transaction()` with `lockForUpdate()` to prevent race conditions.
- Treats `NULL` `extra_hour_status` as `'none'` (records created before migration `2026_07_03`).
- **Auto-reinitialization**: If `current_approval_level_id` is `NULL` and status is `'pending'` (records initialized before groups were configured), calls `initializeWorkflow()` to find the group and assign the first level. Refreshes from DB before continuing.
- Validates the approver belongs to the current level (if a formal level exists).
- Validates previous levels are approved (can't skip levels).
- Creates/updates `ExtraHourApprovalDecision` **only if `currentLevelId` is not NULL** — in direct mode, skips directly to `advanceOrClose()` since `approval_level_id` column is NOT NULL.
- Calls `advanceOrClose()` to move to next level or finalize.

### `bulkDecide(array ids, User approver, string status, array data)`
Iterates through multiple IDs, calling `decide()` for each. Returns `['ok' => [...], 'errors' => [id => message]]` — partial success is allowed.

### `revert(PayrollUser, User actor)`
- Finds the actor's most recent decision and deletes it.
- Recalculates the entire workflow state from remaining decisions.
- If no decisions remain, resets to `'pending'` with first level.

### `canAct(PayrollUser, User user): bool`
Lightweight check: is this user authorized to decide on this record right now? Checks current level's approvers list for the user.

---

## Data Model Relationships

```
Payroll
  ├── ExtraHourCost (cost_per_hour by day_of_week, range_type, user_id)
  └── ExtraHourApprovalGroup
        ├── employees (BelongsToMany → User)
        └── ExtraHourApprovalLevel (ordered by level)
              ├── approvers (BelongsToMany → User)
              └── ExtraHourApprovalDecision
                    ├── payrollUser (FK)
                    ├── approvalLevel (FK)
                    └── approver (FK → User)

PayrollUser (desnormalized)
  ├── extra_hour_status: 'none'|'pending'|'approved'|'rejected'
  └── current_approval_level_id: FK → extra_hour_approval_levels
```

**Why desnormalization?** The composite index `(payroll_id, extra_hour_status, current_approval_level_id)` allows fast queries like "show me all pending approvals for my level in payroll X" without joining through the decisions table.

---

## Cost Configuration

Costs are stored in `extra_hour_costs` with a composite unique key:
- `payroll_id` — which payroll period
- `user_id` — NULL = general cost; specific = override for that employee
- `day_of_week` — 0=Sun…6=Sat, NULL depends on range_type
- `range_type` — `weekday` (Mon-Fri), `weekend` (Sat-Sun), `specific` (exact day)

This allows flexible cost models: one rate for all weekdays, a different rate for weekends, and per-employee overrides.

---

## Dependencies

- **Payroll module** — `PayrollUser::calculateExtraTime()` triggers workflow initialization
- **Users module** — approvals reference users as approvers and as employees in groups
- **Auth module** — action gated by the `canAct()` check and general permissions

---

## Known Limitations & Technical Debt

1. **Desnormalization sync risk**: `extra_hour_status` and `current_approval_level_id` on `payroll_user` must stay in sync with `extra_hour_approval_decisions`. The service handles this, but any direct DB manipulation will break it. **Only `ExtraHourApprovalService` may write these columns** (and `extra-hours:reconcile` for repairs).
2. **No notification system**: When a record moves to a new level, there's no automated notification to the next-level approvers. They must manually check the UI.
3. **No timeouts/auto-escalation**: If an approver never acts, the record stays `pending` indefinitely. No SLA or auto-advance mechanism.
4. **Costs are informational only**: The `extra_hour_costs` table stores rates but there's no payroll calculation that uses them automatically. The cost data is for the pre-payroll report.
5. **Legacy NULL / open items**: `extra_hour_status = 'none'` + `current_approval_level_id = NULL` means "no extra time" or "cleared". A `pending` record with `current_approval_level_id = NULL` is an *orphan*: `extra-hours:audit-states` (read-only) lists them and `extra-hours:reconcile --apply` rescues the ones whose employee has a group, marks the residues (`pending` without hours) as `none`, and leaves the rest as "sin flujo".
6. **Race condition on `decide()`**: The `lockForUpdate()` protects within a single transaction, but two approvers at the same level could theoretically both try to decide. The second will hit the status validation and fail — this is handled gracefully but the UX for the second approver could be confusing.
7. **Repair commands**: `extra-hours:fix-approved-decisions`, `extra-hours:backfill-status` and `extra-hours:repair-orphan-states` are **deprecated and destructive** (they fabricated approval decisions attributing them to the first configured approver). Use `extra-hours:audit-states` + `extra-hours:reconcile` instead. The maintenance HTTP routes now require `auth` + `Ver incidencias` (they used to be public).
8. **Client-side employee scope**: the modal still prefilters by the approver's group/`employees_in_charge` union. If a new rule ever grants approval rights outside those two sources, this client filter must be updated too (otherwise the backend would return the day but the modal would hide it). `tests/Feature/ExtraHourApprovalTest.php` covers the L2-approver-without-direct-reports case.
9. **Reconfiguring groups no longer deletes authorizations** (since 2026-10): saving (`extra-hours-groups.save`) or copying (`extra-hours-copy` / `extra-hours-copy-next`) now performs an **identity upsert** (`ExtraHourApprovalService::applyApprovalGroups()`). A group/level that still exists is updated in place — matched by `id`, or by group name + level number when the payload has no ids — and keeps its decisions. Only two sets of decisions are deleted: (a) those of employees **removed** from a group, and only the **in-flight** ones — days already approved or rejected are never reopened, since that would silently change payroll amounts — and (b) those belonging to removed levels/groups. Afterwards only inconsistent records are relocated (`normalizeWorkflowForPayroll()`, which reuses the surviving decisions), so editing one group never resets the in-flight progress of the others. `resetInFlightForPayroll()` (full reset) is now a manual repair helper only. Covered by `tests/Feature/ExtraHourApprovalGroupSaveTest.php`.
