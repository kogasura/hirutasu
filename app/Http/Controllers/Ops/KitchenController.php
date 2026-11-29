<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\Kitchen;
use App\Models\Operator;
use App\Services\Ops\KitchenDirectory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use LogicException;

/**
 * 運営者の店の一覧・詳細・オーナーの連絡先（設計書 §13-2・§6-1 O-16）。
 */
final class KitchenController extends Controller
{
    public function __construct(private readonly KitchenDirectory $directory) {}

    public function index(): View
    {
        return view('ops.kitchens.index', ['kitchens' => $this->directory->paginate()]);
    }

    public function show(Kitchen $kitchen): View
    {
        return view('ops.kitchens.show', ['kitchen' => $kitchen, 'contact' => null]);
    }

    /**
     * 連絡先は、この POST の返事の詳細の画面にだけ出す（PRG にしない。session に PII を置かない）。
     */
    public function ownerContact(Request $request, Kitchen $kitchen): View
    {
        $operator = $request->user('operator');

        if (! $operator instanceof Operator) {
            throw new LogicException('運営者の組の route で、運営者がいません。');
        }

        $contact = $this->directory->revealOwnerContact($operator, $kitchen);

        return view('ops.kitchens.show', ['kitchen' => $kitchen, 'contact' => $contact]);
    }
}
