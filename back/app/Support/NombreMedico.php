<?php

namespace App\Support;

class NombreMedico
{
    /**
     * Nombre del médico para el saludo «Estimado(a) Dr(a). …»: sin el título que
     * a veces se escribe en la ficha (DR., DRA., DR, DRA, DOCTOR, DOCTORA, sin
     * distinguir mayúsculas ni puntos). El título debe ir seguido de punto o
     * espacio, así «DRAGO» no se recorta. El nombre guardado no cambia.
     */
    public static function paraSaludo(?string $nombre): string
    {
        $nombre = trim((string) $nombre);
        $sinTitulo = trim((string) preg_replace('/^(?:DOCTORA|DOCTOR|DRA|DR)(?:\s*\.\s*|\s+)/iu', '', $nombre));

        return $sinTitulo !== '' ? $sinTitulo : $nombre;
    }

    /** Sin médico real: la solicitud no tiene médico o tiene el genérico «NO ASIGNADO». */
    public static function sinAsignar(?string $nombre): bool
    {
        return mb_strtoupper(trim((string) $nombre)) === 'NO ASIGNADO' || trim((string) $nombre) === '';
    }
}
