<?php

namespace App\Http\Controllers;

use App\Models\Piece;

class PieceController extends Controller
{
    public function __construct()
    {
        $this->authorizeResource(Piece::class);
    }

    public function index()
    {
        $query = Piece::query();
        $query->when(request('with_trashed'), fn ($query) => $query->withTrashed())->search(request('search'));
        $pieces = $query->with(['composer'])->autosort()->paginate(per_page())->withQueryString();

        return view('auto-entities.index', [
            'entities' => $pieces,
            'page_name' => __('Pieces'),
            'page_subname' => __('Pieces overview'),
        ]);
    }

    public function show(Piece $piece)
    {
        return view('pieces.show', [
            'piece' => $piece,
            'page_name' => $piece->title,
        ]);
    }

    public function destroy(Piece $piece)
    {
        $piece->delete();

        return redirect()->back()->with('status', __('Record deleted.'));
    }

    public function restore(Piece $piece)
    {
        $piece->restore();

        return redirect()->back()->with('status', __('Restored.'));
    }
}
