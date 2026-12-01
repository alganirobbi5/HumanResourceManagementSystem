<?php

class EffectivePositionService
{
    public static function resolve($position, $designation, $isLeader, $role)
    {
        $position = trim((string)$position);
        $designation = trim((string)$designation);
        $role = strtolower(trim((string)$role));

        $custom = '';
        if (!self::isGeneric($position)) {
            $custom = $position;
        } elseif (!self::isGeneric($designation)) {
            $custom = $designation;
        }

        if ($custom !== '') {
            $value = $custom;
        } elseif ($isLeader || $role === 'leader') {
            $value = 'Leader';
        } elseif (in_array($role, array('hr', 'super_admin'), true)) {
            $value = 'HR';
        } else {
            $value = 'Employee';
        }

        return array(
            'position_name' => $value,
            'designation_title' => $value,
            'designation_name' => $value,
            'jabatan' => $value,
            'effective_position' => $value
        );
    }

    private static function isGeneric($value)
    {
        $value = strtolower(trim((string)$value));
        return $value === '' || $value === 'employee';
    }
}
