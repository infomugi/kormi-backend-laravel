@extends('errors::minimal')

{{-- Token CSRF tidak cocok: sesi halaman sudah berakhir atau dibuat ulang.
     Terjemahan bawaan tidak tersedia, jadi teksnya ditulis langsung agar
     admin tidak berhenti di halaman Inggris "Page Expired". --}}
@section('title', 'Halaman Berakhir')
@section('code', '419')
@section('message', 'Sesi halaman ini sudah berakhir. Muat ulang halaman, lalu ulangi tindakan Anda.')
