<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Satu jenis voucher dalam paket yang dibayar outlet: jumlah × harga jual satuan. */
class DepositVoucherLine extends Model
{
    protected $fillable = ['deposit_id', 'product_id', 'product_name', 'qty', 'unit_price'];

    protected $casts = ['qty' => 'integer', 'unit_price' => 'float', 'product_id' => 'integer'];

    public function deposit()
    {
        return $this->belongsTo(Deposit::class);
    }

    /** Nama jenis untuk tampilan & pengelompokan: nama paket, atau harganya bila tanpa nama. */
    public function label(): string
    {
        return $this->product_name ?: 'Voucher Rp ' . number_format($this->unit_price, 0, ',', '.');
    }
}
