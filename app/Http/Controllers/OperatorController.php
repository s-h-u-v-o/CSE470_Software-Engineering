<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

class OperatorController extends Controller
{
    /**
     * Display the operator registry and roster.
     */
    public function index()
    {
        // Fetch all users, eager loading their authorizations and shifts to prevent N+1 query issues
        $operators = User::with(['authorizations.assetCategory', 'shifts'])->get();
        
        return view('operators.index', compact('operators'));
    }
}