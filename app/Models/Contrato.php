<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
class Contrato extends Model
{
    public $table = 'contratos';
    use SoftDeletes;
    public $fillable = [
        'fecha_inicio',
        'fecha_fin',
        'numero',
        'cliente_id',
        'tipo_contrato',
        'vigencia_contrato',
        'duracion_anios',
        'costo_instalacion',
        'total',
        'forma_pago',
        'estado',
        'no_facturado',
        'periodicidad_cuota',
        'motivo_anulacion',
        'fecha_anulacion',
        'firma_arrendador',
        'firma_cliente',
        'kuti_subscription_id',
        'kuti_subscription_status',
        'kuti_subscription_checkout_url',
        'kuti_subscription_frequency',
        'kuti_subscription_amount',
        'kuti_subscription_next_charge_at',
        'kuti_subscription_charge_time',
        'acta_variables',
        'certificado_fecha_vencimiento',
        'certificado_pin',
    ];

    protected $casts = [
        'fecha_inicio' => 'date',
        'fecha_fin' => 'date',
        'numero' => 'string',
        'tipo_contrato' => 'string',
        'vigencia_contrato' => 'string',
        'duracion_anios' => 'int',
        'costo_instalacion' => 'decimal:2',
        'total' => 'decimal:2',
        'forma_pago' => 'string',
        'estado' => 'string',
        'no_facturado' => 'boolean',
        'periodicidad_cuota' => 'string',
        'fecha_anulacion' => 'date',
        'kuti_subscription_amount' => 'decimal:2',
        'kuti_subscription_next_charge_at' => 'datetime',
        'acta_variables' => 'array',
        'certificado_fecha_vencimiento' => 'date',
        'certificado_pin' => 'encrypted',
    ];

    public static array $rules = [
        'fecha_inicio' => 'required',
        'fecha_fin' => 'required',
        'numero' => 'required|string|max:255',
        'cliente_id' => 'required',
        'tipo_contrato' => 'required|string|max:255',
        'vigencia_contrato' => 'nullable|string|max:255',
        'duracion_anios' => 'nullable|integer|min:1',
        'costo_instalacion' => 'nullable|numeric|min:0',
        'total' => 'required|numeric',
        'forma_pago' => 'required|string|max:255',
        'estado' => 'nullable|string|max:255',
        'no_facturado' => 'nullable|boolean',
        'periodicidad_cuota' => 'nullable|string|max:255',
        'motivo_anulacion' => 'nullable|string',
        'fecha_anulacion' => 'nullable|date',
        'created_at' => 'nullable',
        'updated_at' => 'nullable',
        'deleted_at' => 'nullable'
    ];

    public function cliente(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Cliente::class, 'cliente_id');
    }

    public function cuotas(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Cuota::class, 'contrato_id');
    }

    public function contratoProductoModulos(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ContratoProductoModulo::class, 'contrato_id');
    }

    public function documentos(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ContratoDocumento::class, 'contrato_id');
    }

    public function noDebeFacturarse(): bool
    {
        return (bool) $this->no_facturado || (bool) $this->cliente?->noDebeFacturarse();
    }

    	public function notificaciones()
	{
		return $this->hasMany(Notificacione::class);
	}
}
