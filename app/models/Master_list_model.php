<?php
defined('PREVENT_DIRECT_ACCESS') OR exit('No direct script access allowed');

require_once APP_DIR . 'libraries/Audit_logger.php';

/**
 * Master-list import: one row per farm parcel (farmer + parcel + current
 * planting), matched by RSBSA registry number so the same list can be
 * imported again each season. Existing farmers and farms are updated,
 * new ones created, and a planting is added unless it is already recorded.
 * A preview runs every check and reports what would happen without writing.
 */
class Master_list_model extends Model
{
    private $barangays = null;
    private $varieties = null;
    private $crops = null;

    public function __construct()
    {
        parent::__construct();
        lava_instance()->call->database();
    }

    public function process(array $user, array $rows, $commit)
    {
        $results = [];
        $summary = ['farmersNew' => 0, 'farmersUpdated' => 0, 'farmsNew' => 0, 'farmsUpdated' => 0, 'plantingsNew' => 0, 'unchanged' => 0, 'errors' => 0];
        $seenFarmers = [];
        $seenFarms = [];
        foreach ($rows as $row) {
            $line = $row['line'];
            try {
                $plan = $this->plan_row($user, $row['values'], $seenFarmers, $seenFarms);
                if ($commit) {
                    $this->apply($user, $plan);
                }
                $seenFarmers[strtolower($plan['farmer']['registry_number'])] = true;
                $seenFarms[strtolower($plan['farmer']['registry_number'] . '|' . $plan['farm']['farm_name'])] = true;
                foreach (['farmer' => 'farmers', 'farm' => 'farms'] as $part => $key) {
                    if ($plan[$part . 'Action'] === 'new') $summary[$key . 'New']++;
                    if ($plan[$part . 'Action'] === 'update') $summary[$key . 'Updated']++;
                }
                if ($plan['plantingAction'] === 'new') $summary['plantingsNew']++;
                if ($plan['farmerAction'] !== 'new' && $plan['farmerAction'] !== 'update' && $plan['farmAction'] !== 'new'
                    && $plan['farmAction'] !== 'update' && $plan['plantingAction'] !== 'new') {
                    $summary['unchanged']++;
                }
                $results[] = [
                    'line' => $line,
                    'farmer' => $plan['farmer']['display_name'],
                    'farm' => $plan['farm']['farm_name'],
                    'barangay' => $plan['barangay']['name'],
                    'farmerAction' => $plan['farmerAction'],
                    'farmAction' => $plan['farmAction'],
                    'plantingAction' => $plan['plantingAction'],
                    'planting' => $plan['planting'] ? $plan['planting']['label'] : null,
                    'changes' => $plan['changes'],
                ];
            } catch (InvalidArgumentException $exception) {
                $summary['errors']++;
                $results[] = ['line' => $line, 'error' => $exception->getMessage()];
            }
        }
        return ['summary' => $summary, 'rows' => $results];
    }

    /** Validates one row and works out what would change, without writing. */
    private function plan_row(array $user, array $v, array $seenFarmers, array $seenFarms)
    {
        $registry = $this->text($v['rsbsaNumber'] ?? '', 80, 'RSBSA number', true);
        $barangay = $this->barangay($v['barangay'] ?? '');
        if ($user['role_slug'] === 'barangay_personnel' && (int) $barangay['id'] !== (int) $user['barangay_id']) {
            throw new InvalidArgumentException('You can import only farmers in your assigned barangay.');
        }
        $farmerData = [
            'registry_number' => $registry,
            'first_name' => $this->text($v['firstName'] ?? '', 100, 'First name', true),
            'middle_name' => $this->text($v['middleName'] ?? '', 100, 'Middle name', false),
            'last_name' => $this->text($v['lastName'] ?? '', 100, 'Last name', true),
            'suffix' => $this->text($v['suffix'] ?? '', 30, 'Suffix', false),
            'sex' => $this->sex($v['sex'] ?? ''),
            'birth_date' => $this->date($v['birthDate'] ?? '', 'Birth date'),
            'phone' => $this->text($v['phone'] ?? '', 40, 'Phone', false),
            'address' => $this->text($v['address'] ?? '', 500, 'Address', false),
            'primary_livelihood' => $this->text($v['primaryLivelihood'] ?? '', 150, 'Livelihood', false),
        ];
        $farmData = [
            'farm_name' => $this->text($v['farmName'] ?? '', 150, 'Farm name', true),
            'location_description' => $this->text($v['locationDescription'] ?? '', 500, 'Location', false),
            'ownership_type' => $this->text($v['ownershipType'] ?? '', 80, 'Ownership type', false),
            'latitude' => $this->number($v['latitude'] ?? '', -90, 90, 'Latitude'),
            'longitude' => $this->number($v['longitude'] ?? '', -180, 180, 'Longitude'),
            'area_hectares' => $this->number($v['areaHectares'] ?? '', 0.0001, 100000, 'Area (hectares)'),
        ];
        if (($farmData['latitude'] === null) !== ($farmData['longitude'] === null)) {
            throw new InvalidArgumentException('Give both latitude and longitude, or neither.');
        }

        $changes = [];
        $existingFarmer = $this->db->raw(
            'SELECT farmers.*, barangays.name AS barangay_name FROM farmers
             INNER JOIN barangays ON barangays.id = farmers.barangay_id
             WHERE farmers.registry_number = ? AND farmers.deleted_at IS NULL LIMIT 1',
            [$registry]
        )->fetch(PDO::FETCH_ASSOC);
        if ($existingFarmer) {
            if ((int) $existingFarmer['barangay_id'] !== (int) $barangay['id']) {
                throw new InvalidArgumentException("RSBSA {$registry} is registered in {$existingFarmer['barangay_name']}, not {$barangay['name']}. Transfers are done on the Farmers page.");
            }
            if ($user['role_slug'] === 'barangay_personnel' && (int) $existingFarmer['barangay_id'] !== (int) $user['barangay_id']) {
                throw new InvalidArgumentException('This farmer is outside your assigned barangay.');
            }
            $farmerUpdates = [];
            foreach ($farmerData as $column => $value) {
                if ($value !== null && (string) $existingFarmer[$column] !== (string) $value) {
                    $farmerUpdates[$column] = $value;
                }
            }
            $farmerAction = $farmerUpdates ? 'update' : 'unchanged';
            if ($farmerUpdates) $changes[] = 'Farmer: ' . implode(', ', array_keys($farmerUpdates));
        } else {
            $farmerUpdates = [];
            $farmerAction = isset($seenFarmers[strtolower($registry)]) ? 'unchanged' : 'new';
        }

        $existingFarm = $existingFarmer ? $this->db->raw(
            'SELECT * FROM farms WHERE farmer_id = ? AND LOWER(farm_name) = LOWER(?) AND deleted_at IS NULL LIMIT 1',
            [(int) $existingFarmer['id'], $farmData['farm_name']]
        )->fetch(PDO::FETCH_ASSOC) : null;
        $farmUpdates = [];
        if ($existingFarm) {
            foreach ($farmData as $column => $value) {
                if ($value === null || $column === 'farm_name') continue;
                $current = $existingFarm[$column];
                $differs = is_float($value) ? ($current === null || abs((float) $current - $value) > 0.0000001) : (string) $current !== (string) $value;
                if ($differs) $farmUpdates[$column] = $value;
            }
            $farmAction = $farmUpdates ? 'update' : 'unchanged';
            if ($farmUpdates) $changes[] = 'Farm: ' . implode(', ', array_keys($farmUpdates));
        } else {
            $farmAction = isset($seenFarms[strtolower($registry . '|' . $farmData['farm_name'])]) ? 'unchanged' : 'new';
        }

        $planting = $this->planting($v, $farmData['area_hectares'] ?? ($existingFarm['area_hectares'] ?? null));
        $plantingAction = 'none';
        if ($planting) {
            $plantingAction = 'new';
            if ($existingFarm) {
                $exists = $planting['type'] === 'rice'
                    ? $this->db->raw('SELECT id FROM rice_plantings WHERE farm_id = ? AND planting_date = ? AND rice_variety_id = ? AND deleted_at IS NULL LIMIT 1', [(int) $existingFarm['id'], $planting['date'], $planting['commodityId']])->fetchColumn()
                    : $this->db->raw('SELECT id FROM crop_plantings WHERE farm_id = ? AND planting_date = ? AND crop_type_id = ? AND deleted_at IS NULL LIMIT 1', [(int) $existingFarm['id'], $planting['date'], $planting['commodityId']])->fetchColumn();
                if ($exists) $plantingAction = 'unchanged';
            }
        }

        $farmerData['display_name'] = trim(implode(' ', array_filter([$farmerData['first_name'], $farmerData['middle_name'], $farmerData['last_name'], $farmerData['suffix']])));
        return [
            'barangay' => $barangay,
            'farmer' => $farmerData,
            'farmerAction' => $farmerAction,
            'farmerUpdates' => $farmerUpdates,
            'existingFarmer' => $existingFarmer,
            'farm' => $farmData,
            'farmAction' => $farmAction,
            'farmUpdates' => $farmUpdates,
            'existingFarm' => $existingFarm,
            'planting' => $planting,
            'plantingAction' => $plantingAction,
            'changes' => $changes,
        ];
    }

    /** Writes one planned row in its own transaction. */
    private function apply(array $user, array $plan)
    {
        $userId = (int) $user['id'];
        $barangayId = (int) $plan['barangay']['id'];
        $audit = new Audit_logger($this->db);
        $this->db->transaction();
        try {
            // Re-read: an earlier row in the same file may have created it.
            $farmer = $plan['existingFarmer'] ?: $this->db->raw(
                'SELECT * FROM farmers WHERE registry_number = ? AND deleted_at IS NULL LIMIT 1',
                [$plan['farmer']['registry_number']]
            )->fetch(PDO::FETCH_ASSOC);
            if (!$farmer) {
                $f = $plan['farmer'];
                $this->db->raw(
                    'INSERT INTO farmers (barangay_id, registry_number, first_name, middle_name, last_name, suffix, sex,
                        birth_date, phone, address, primary_livelihood, is_active, created_by, updated_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)',
                    [$barangayId, $f['registry_number'], $f['first_name'], $f['middle_name'], $f['last_name'], $f['suffix'], $f['sex'],
                     $f['birth_date'], $f['phone'], $f['address'], $f['primary_livelihood'], $userId, $userId]
                );
                $farmerId = (int) $this->db->raw('SELECT LAST_INSERT_ID()')->fetchColumn();
                $audit->record($userId, $user['role_slug'], $barangayId, 'import_create', 'farmers', $farmerId, null, ['registry_number' => $f['registry_number'], 'source' => 'master_list']);
            } else {
                $farmerId = (int) $farmer['id'];
                if ($plan['farmerUpdates']) {
                    $sets = implode(', ', array_map(static function ($column) { return $column . ' = ?'; }, array_keys($plan['farmerUpdates'])));
                    $this->db->raw('UPDATE farmers SET ' . $sets . ', updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?',
                        array_merge(array_values($plan['farmerUpdates']), [$userId, $farmerId]));
                    $audit->record($userId, $user['role_slug'], $barangayId, 'import_update', 'farmers', $farmerId,
                        array_intersect_key($farmer, $plan['farmerUpdates']), $plan['farmerUpdates']);
                }
            }

            $farm = $plan['existingFarm'] ?: $this->db->raw(
                'SELECT * FROM farms WHERE farmer_id = ? AND LOWER(farm_name) = LOWER(?) AND deleted_at IS NULL LIMIT 1',
                [$farmerId, $plan['farm']['farm_name']]
            )->fetch(PDO::FETCH_ASSOC);
            if (!$farm) {
                $d = $plan['farm'];
                $this->db->raw(
                    'INSERT INTO farms (barangay_id, farmer_id, farm_name, location_description, latitude, longitude, area_hectares, ownership_type)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$barangayId, $farmerId, $d['farm_name'], $d['location_description'], $d['latitude'], $d['longitude'], $d['area_hectares'], $d['ownership_type']]
                );
                $farmId = (int) $this->db->raw('SELECT LAST_INSERT_ID()')->fetchColumn();
                $audit->record($userId, $user['role_slug'], $barangayId, 'import_create', 'farms', $farmId, null, ['farm_name' => $d['farm_name'], 'source' => 'master_list']);
            } else {
                $farmId = (int) $farm['id'];
                if ($plan['farmUpdates']) {
                    $sets = implode(', ', array_map(static function ($column) { return $column . ' = ?'; }, array_keys($plan['farmUpdates'])));
                    $this->db->raw('UPDATE farms SET ' . $sets . ', updated_at = UTC_TIMESTAMP() WHERE id = ?',
                        array_merge(array_values($plan['farmUpdates']), [$farmId]));
                    $audit->record($userId, $user['role_slug'], $barangayId, 'import_update', 'farms', $farmId,
                        array_intersect_key($farm, $plan['farmUpdates']), $plan['farmUpdates']);
                }
            }

            $p = $plan['planting'];
            if ($p && $plan['plantingAction'] === 'new') {
                if ($p['type'] === 'rice') {
                    $duplicate = $this->db->raw('SELECT id FROM rice_plantings WHERE farm_id = ? AND planting_date = ? AND rice_variety_id = ? AND deleted_at IS NULL LIMIT 1', [$farmId, $p['date'], $p['commodityId']])->fetchColumn();
                    if (!$duplicate) {
                        $maturity = (new DateTimeImmutable($p['date']))->modify('+' . $p['growthDays'] . ' days')->format('Y-m-d');
                        $this->db->raw(
                            'INSERT INTO rice_plantings (barangay_id, farmer_id, farm_id, rice_variety_id, planting_date, expected_maturity_date, area_hectares, season, notes, created_by)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                            [$barangayId, $farmerId, $farmId, $p['commodityId'], $p['date'], $maturity, $p['area'], $p['season'], 'Imported from master list.', $userId]
                        );
                        $audit->record($userId, $user['role_slug'], $barangayId, 'import_create', 'rice_plantings', (int) $this->db->raw('SELECT LAST_INSERT_ID()')->fetchColumn(), null, ['expected_maturity_date' => $maturity, 'source' => 'master_list']);
                    }
                } else {
                    $duplicate = $this->db->raw('SELECT id FROM crop_plantings WHERE farm_id = ? AND planting_date = ? AND crop_type_id = ? AND deleted_at IS NULL LIMIT 1', [$farmId, $p['date'], $p['commodityId']])->fetchColumn();
                    if (!$duplicate) {
                        $this->db->raw(
                            'INSERT INTO crop_plantings (barangay_id, farmer_id, farm_id, crop_type_id, planting_date, expected_harvest_date, area_hectares, season, notes, created_by)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                            [$barangayId, $farmerId, $farmId, $p['commodityId'], $p['date'], $p['expectedHarvest'], $p['area'], $p['season'], 'Imported from master list.', $userId]
                        );
                        $audit->record($userId, $user['role_slug'], $barangayId, 'import_create', 'crop_plantings', (int) $this->db->raw('SELECT LAST_INSERT_ID()')->fetchColumn(), null, ['source' => 'master_list']);
                    }
                }
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->roll_back();
            if ($exception instanceof PDOException && (string) $exception->getCode() === '23000') {
                throw new InvalidArgumentException('A record with the same unique value already exists.');
            }
            throw $exception;
        }
    }

    private function planting(array $v, $area)
    {
        $commodity = trim((string) ($v['commodity'] ?? ''));
        $date = $this->date($v['plantingDate'] ?? '', 'Planting date');
        if ($commodity === '' && $date === null) return null;
        if ($commodity === '' || $date === null) {
            throw new InvalidArgumentException('Give both the commodity and the planting date, or leave both empty.');
        }
        $season = $this->text($v['season'] ?? '', 80, 'Season', false);
        $key = $this->normalize($commodity);
        foreach ($this->varieties() as $variety) {
            $name = $this->normalize($variety['name']);
            // "NSIC Rc 222" matches "NSIC Rc 222 (Tubigan 18)".
            if ($name === $key || strpos($name, $key) === 0 || strpos($name, '(' . $key . ')') !== false) {
                return ['type' => 'rice', 'commodityId' => (int) $variety['id'], 'growthDays' => (int) $variety['growth_duration_days'],
                    'date' => $date, 'expectedHarvest' => null, 'area' => $area, 'season' => $season, 'label' => 'Rice - ' . $variety['name'] . ' - ' . $date];
            }
        }
        foreach ($this->crops() as $crop) {
            if ($this->normalize($crop['name']) === $key) {
                $expected = $this->date($v['expectedHarvestDate'] ?? '', 'Expected harvest date');
                if ($expected !== null && $expected < $date) {
                    throw new InvalidArgumentException('The expected harvest date is before the planting date.');
                }
                return ['type' => 'crop', 'commodityId' => (int) $crop['id'], 'growthDays' => null, 'date' => $date,
                    'expectedHarvest' => $expected, 'area' => $area, 'season' => $season, 'label' => $crop['name'] . ' - ' . $date];
            }
        }
        throw new InvalidArgumentException("Commodity \"{$commodity}\" is not a configured rice variety or crop type.");
    }

    private function barangay($value)
    {
        $key = $this->normalize($value);
        if ($key === '') throw new InvalidArgumentException('Barangay is required.');
        if ($this->barangays === null) {
            $this->barangays = $this->db->raw('SELECT id, code, name FROM barangays WHERE is_active = 1 AND is_sample = 0 AND deleted_at IS NULL')->fetchAll(PDO::FETCH_ASSOC);
        }
        foreach ($this->barangays as $barangay) {
            if ($this->normalize($barangay['name']) === $key || $this->normalize((string) $barangay['code']) === $key || (string) $barangay['id'] === trim((string) $value)) {
                return $barangay;
            }
        }
        throw new InvalidArgumentException("Barangay \"{$value}\" is not an active barangay in the system.");
    }

    private function varieties()
    {
        if ($this->varieties === null) {
            $this->varieties = $this->db->raw('SELECT id, name, growth_duration_days FROM rice_varieties WHERE is_active = 1 AND is_sample = 0 AND growth_duration_days IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC);
        }
        return $this->varieties;
    }

    private function crops()
    {
        if ($this->crops === null) {
            $this->crops = $this->db->raw('SELECT id, name FROM crop_types WHERE is_active = 1 AND is_sample = 0')->fetchAll(PDO::FETCH_ASSOC);
        }
        return $this->crops;
    }

    private function normalize($value)
    {
        return strtolower(preg_replace('/\s+/', ' ', trim(str_replace(['.', '-', '_'], ' ', (string) $value))));
    }

    private function text($value, $max, $label, $required)
    {
        $value = trim((string) $value);
        if ($value === '') {
            if ($required) throw new InvalidArgumentException("{$label} is required.");
            return null;
        }
        if (mb_strlen($value) > $max) throw new InvalidArgumentException("{$label} is longer than {$max} characters.");
        return $value;
    }

    private function sex($value)
    {
        $value = strtolower(trim((string) $value));
        if ($value === '') return null;
        if (in_array($value, ['m', 'male', 'lalaki'], true)) return 'Male';
        if (in_array($value, ['f', 'female', 'babae'], true)) return 'Female';
        throw new InvalidArgumentException('Sex must be Male or Female.');
    }

    private function date($value, $label)
    {
        $value = trim((string) $value);
        if ($value === '') return null;
        foreach (['!Y-m-d', '!m/d/Y', '!n/j/Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);
            if ($date && $date->format(ltrim($format, '!')) === $value) return $date->format('Y-m-d');
        }
        throw new InvalidArgumentException("{$label} must be a date such as 2026-11-12 or 11/12/2026.");
    }

    private function number($value, $min, $max, $label)
    {
        $value = trim(str_replace(',', '', (string) $value));
        if ($value === '') return null;
        if (!is_numeric($value) || (float) $value < $min || (float) $value > $max) {
            throw new InvalidArgumentException("{$label} is not a valid number.");
        }
        return (float) $value;
    }
}
