<?php

namespace App\Jobs;

use App\Models\Business;
use App\Services\CustomDomain\DomainManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Pasang domain sendiri di Nginx Proxy Manager (penerbitan sertifikat bisa makan waktu ±1 menit). */
class ProvisionCustomDomain implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 240;

    public function __construct(public int $businessId)
    {
    }

    public function handle(DomainManager $manager): void
    {
        $business = Business::find($this->businessId);
        if ($business && $business->domain_status === 'provisioning') {
            $manager->provision($business);
        }
    }
}
