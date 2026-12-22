<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['company_id', 'sale_id', 'whatsapp_campaign_id', 'customer_id', 'recipient', 'template', 'provider_id', 'status', 'error', 'user_id', 'status_at'])]
class WhatsappMessage extends Model
{
    use BelongsToCompany, HasPublicUuid;

    public const STATUS_RANK = ['queued' => 0, 'failed' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    public const UNCONFIRMED = 'The WhatsApp service gave a server error after taking the bill, so delivery is not confirmed.';

    public const UNCONFIRMED_MESSAGE = 'The WhatsApp service gave a server error after taking the message, so delivery is not confirmed.';

    public function isUnconfirmed(): bool
    {
        return $this->status === 'sent' && in_array($this->error, [self::UNCONFIRMED, self::UNCONFIRMED_MESSAGE], true);
    }

    protected function casts(): array
    {
        return [
            'status_at' => 'datetime',
        ];
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'queued' => 'Waiting',
            'sent' => 'Sent',
            'delivered' => 'Delivered',
            'read' => 'Read by customer',
            'failed' => 'Failed',
            default => ucfirst((string) $this->status),
        };
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(WhatsappCampaign::class, 'whatsapp_campaign_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
