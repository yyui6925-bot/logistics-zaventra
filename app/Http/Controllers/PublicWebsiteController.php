<?php

namespace App\Http\Controllers;

class PublicWebsiteController extends Controller
{
    public function index()
    {
        return view('welcome');
    }
}
