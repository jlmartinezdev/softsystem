<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class ApiToken extends Model
{
    protected $table = 'api_tokens';
    public $timestamps = false;

    protected $fillable = [
        'cod_usuarios',
        'nombre',
        'token_hash',
        'last_used_at',
        'expires_at',
        'created_at',
    ];

    public function usuario()
    {
        return $this->belongsTo(User::class, 'cod_usuarios', 'cod_usuarios');
    }

    /**
     * Crea la tabla si el hosting todavía no corrió la migración.
     */
    public static function ensureTable()
    {
        if (Schema::hasTable('api_tokens')) {
            return;
        }

        Schema::create('api_tokens', function ($table) {
            $table->increments('id');
            $table->unsignedInteger('cod_usuarios')->index();
            $table->string('nombre', 80)->nullable();
            $table->string('token_hash', 64)->unique();
            $table->dateTime('last_used_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('created_at')->nullable();
        });
    }
}
