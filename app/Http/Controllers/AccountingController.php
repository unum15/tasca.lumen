<?php

namespace App\Http\Controllers;

use App\Accounting\AccountingDocument;
use App\Accounting\LedgerAccount;
use App\Accounting\Reports;
use App\Client;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Read-only accounting (PHREEBOOKS_PLAN.md, step 2). Every route needs the
 * view-accounting permission. Dates are YYYY-MM-DD and default to today; a range
 * defaults to the start of today's fiscal year.
 */
class AccountingController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    private function allowed(Request $request)
    {
        if (!$request->user()->can('view-accounting')) {
            return response()->json(['error' => 'You may not see the accounting.'], 403);
        }
        return null;
    }

    private function date(Request $request, string $field, ?string $default = null): string
    {
        $this->validate($request, [$field => 'nullable|date_format:Y-m-d']);
        return $request->input($field) ?: ($default ?? date('Y-m-d'));
    }

    /** Runs a report; a date outside the periods, or a bad range, is a 422. */
    private function report(Request $request, callable $report)
    {
        if ($refused = $this->allowed($request)) {
            return $refused;
        }
        try {
            return ['data' => $report()];
        } catch (InvalidArgumentException $e) {
            return response()->json(['date' => [$e->getMessage()]], 422);
        }
    }

    private function range(Request $request): array
    {
        $to = $this->date($request, 'to');
        $from = $request->input('from') ? $this->date($request, 'from') : null;
        return [$from ?? Reports::fiscalYearStart($to), $to];
    }

    public function trialBalance(Request $request)
    {
        return $this->report($request, function () use ($request) {
            return Reports::trialBalance($this->date($request, 'as_of'));
        });
    }

    public function incomeStatement(Request $request)
    {
        return $this->report($request, function () use ($request) {
            [$from, $to] = $this->range($request);
            return Reports::incomeStatement($from, $to);
        });
    }

    public function balanceSheet(Request $request)
    {
        return $this->report($request, function () use ($request) {
            return Reports::balanceSheet($this->date($request, 'as_of'));
        });
    }

    public function register(Request $request, $id)
    {
        return $this->report($request, function () use ($request, $id) {
            [$from, $to] = $this->range($request);
            return Reports::register(LedgerAccount::findOrFail($id), $from, $to);
        });
    }

    public function aging(Request $request, $side)
    {
        return $this->report($request, function () use ($request, $side) {
            return Reports::aging($side, $this->date($request, 'as_of'));
        });
    }

    public function client(Request $request, $id)
    {
        return $this->report($request, function () use ($request, $id) {
            return Reports::clientHistory(Client::findOrFail($id)->id, $this->date($request, 'as_of'));
        });
    }

    public function document(Request $request, $id)
    {
        return $this->report($request, function () use ($id) {
            return Reports::document(AccountingDocument::findOrFail($id));
        });
    }
}
