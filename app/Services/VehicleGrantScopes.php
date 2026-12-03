<?php
namespace App\Services;

/** Explicit scopes are a restriction on an individual grant, never a tenant role. Null means legacy contract. */
final class VehicleGrantScopes
{
    public const KEYS=['documents_read','documents_write','finance_read','finance_write','profile_write'];

    public static function resolve(object $row): array
    {
        if (($row->scope_json ?? null) === null) {
            return array_values(array_filter(self::KEYS,fn($key)=>str_ends_with($key,'_read') || (bool)$row->allow_write));
        }
        $raw=self::explicit($row);
        if ($raw===null) return [];
        $scopes=array_values(array_intersect(self::KEYS,$raw));
        foreach (['finance','documents'] as $area) {
            if (!in_array($area.'_read',$scopes,true)) $scopes=array_values(array_diff($scopes,[$area.'_write']));
        }
        return $scopes;
    }

    private static function explicit(object $row): ?array
    {
        $raw=json_decode((string)$row->scope_json,true);
        if(!is_array($raw)||!array_is_list($raw))return null;
        foreach($raw as $key)if(!is_string($key)||!in_array($key,self::KEYS,true))return null;
        if(count(array_unique($raw))!==count($raw))return null;
        foreach(['finance','documents'] as $area)if(in_array($area.'_write',$raw,true)&&!in_array($area.'_read',$raw,true))return null;
        return $raw;
    }

    public static function valid(object $row): bool
    {
        return ($row->scope_json??null)===null||(self::explicit($row)!==null&&(bool)$row->allow_write===self::full($row));
    }

    public static function normalize(array $scopes): array
    {
        $scopes=array_values(array_intersect(self::KEYS,$scopes));
        foreach (['finance','documents'] as $area) {
            if (in_array($area.'_write',$scopes,true)&&!in_array($area.'_read',$scopes,true))
                throw \Illuminate\Validation\ValidationException::withMessages(['scopes'=>'A escrita exige leitura da mesma área.']);
        }
        return $scopes;
    }

    public static function allows(object $row,string $scope):bool{return in_array($scope,self::resolve($row),true);}
    public static function full(object $row):bool{return count(self::resolve($row))===count(self::KEYS);}
    public static function digest(object $row):?string
    {
        if (($row->scope_json??null)===null)return null;
        abort_unless(self::valid($row),409,'Escopo inválido. Solicite novo convite.');
        return hash('sha256',json_encode([(int)$row->id,(bool)$row->include_history,self::resolve($row)],JSON_THROW_ON_ERROR));
    }

    public static function present(object $row):object
    {
        $row->scopes=self::resolve($row);
        $row->scope_digest=self::valid($row)?self::digest($row):null;
        // Old clients cannot infer that individual write permissions grant all writes.
        $row->allow_write=self::full($row);
        unset($row->scope_json);
        return $row;
    }
}
