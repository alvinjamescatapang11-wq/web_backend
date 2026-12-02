<?php
defined('PREVENT_DIRECT_ACCESS') OR exit('No direct script access allowed');

/**
 * Master-list import: one row per farm parcel (farmer + parcel + current
 * planting), matched by RSBSA registry number so the same list can be
 * imported again each season. Existing farmers and farms are updated,
 * new ones created, and a planting is added unless it is already recorded.
 * A preview runs every check and reports what would happen without writing.
 *
 * Built for a slow database link: existing records are read in a few bulk
 * queries and new records are written with multi-row inserts inside one
 * transaction, so the number of database round trips does not grow with
 * the size of the file.
 */
class Master_list_model extends Model
{
    const CHUNK = 200;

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
        // 1. Validate every row in memory (reference lists are read once).
        $parsed = [];
        $results = [];
        foreach ($rows as $row) {
            try {
                $parsed[] = ['line' => $row['line']] + $this->parse_row($user, $row['values']);
            } catch (InvalidArgumentException $exception) {
                $results[$row['line']] = ['line' => $row['line'], 'error' => $exception->getMessage()];
            }
        }

        // 2. Read the existing farmers, their farms and plantings in bulk.
        $registries = array_values(array_unique(array_map(static function ($row) { return $row['farmer']['registry_number']; }, $parsed)));
        $farmers = [];
        foreach ($this->select_in(
            'SELECT farmers.*, barangays.name AS barangay_name FROM farmers
             INNER JOIN barangays ON barangays.id = farmers.barangay_id
             WHERE farmers.deleted_at IS NULL AND farmers.registry_number IN (%s)', $registries) as $farmer) {
            $farmers[strtolower($farmer['registry_number'])] = $farmer;
        }
        $farms = [];
        $farmIds = [];
        foreach ($this->select_in('SELECT * FROM farms WHERE deleted_at IS NULL AND farmer_id IN (%s)', array_column($farmers, 'id')) as $farm) {
            $farms[$farm['farmer_id'] . '|' . strtolower($farm['farm_name'])] = $farm;
            $farmIds[] = (int) $farm['id'];
        }
        $plantings = [];
        foreach ($this->select_in('SELECT farm_id, planting_date, rice_variety_id AS commodity_id FROM rice_plantings WHERE deleted_at IS NULL AND farm_id IN (%s)', $farmIds) as $p) {
            $plantings['rice|' . $p['farm_id'] . '|' . $p['planting_date'] . '|' . $p['commodity_id']] = true;
        }
        foreach ($this->select_in('SELECT farm_id, planting_date, crop_type_id AS commodity_id FROM crop_plantings WHERE deleted_at IS NULL AND farm_id IN (%s)', $farmIds) as $p) {
            $plantings['crop|' . $p['farm_id'] . '|' . $p['planting_date'] . '|' . $p['commodity_id']] = true;
        }

        // 3. Work out what each row changes; rows later in the file see earlier ones.
        $plans = [];
        $newFarmers = [];
        $newFarms = [];
        $newPlantings = [];
        $summary = ['farmersNew' => 0, 'farmersUpdated' => 0, 'farmsNew' => 0, 'farmsUpdated' => 0, 'plantingsNew' => 0, 'unchanged' => 0, 'errors' => 0];
        foreach ($parsed as $row) {
            try {
                $plan = $this->plan($user, $row, $farmers, $farms, $plantings, $newFarmers, $newFarms, $newPlantings);
            } catch (InvalidArgumentException $exception) {
                $results[$row['line']] = ['line' => $row['line'], 'error' => $exception->getMessage()];
                continue;
            }
            $plans[] = $plan;
            if ($plan['farmerAction'] === 'new') $summary['farmersNew']++;
            if ($plan['farmerAction'] === 'update') $summary['farmersUpdated']++;
            if ($plan['farmAction'] === 'new') $summary['farmsNew']++;
            if ($plan['farmAction'] === 'update') $summary['farmsUpdated']++;
            if ($plan['plantingAction'] === 'new') $summary['plantingsNew']++;
            if (!in_array('new', [$plan['farmerAction'], $plan['farmAction'], $plan['plantingAction']], true)
                && !in_array('update', [$plan['farmerAction'], $plan['farmAction']], true)) {
                $summary['unchanged']++;
            }
            $results[$row['line']] = [
                'line' => $row['line'],
                'farmer' => $row['farmer']['display_name'],
                'farm' => $row['farm']['farm_name'],
                'barangay' => $row['barangay']['name'],
                'farmerAction' => $plan['farmerAction'],
                'farmAction' => $plan['farmAction'],
                'plantingAction' => $plan['plantingAction'],
                'planting' => $row['planting'] ? $row['planting']['label'] : null,
                'changes' => $plan['changes'],
            ];
        }
        ksort($results);
        $summary['errors'] = count(array_filter($results, static function ($row) { return isset($row['error']); }));

        if ($commit && ($newFarmers || $newFarms || $newPlantings || array_filter($plans, static function ($plan) { return $plan['farmerUpdates'] || $plan['farmUpdates']; }))) {
            $this->write($user, $plans, $newFarmers, $newFarms, $newPlantings);
        }
        return ['summary' => $summary, 'rows' => array_values($results)];
    }

    /** Validates one row without touching the database. */
    private function parse_row(array $user, array $v)
    {
        $barangay = $this->barangay($v['barangay'] ?? '');
        if ($user['role_slug'] === 'barangay_personnel' && (int) $barangay['id'] !== (int) $user['barangay_id']) {
            throw new InvalidArgumentException('You can import only farmers in your assigned barangay.');
        }
        $farmer = [
            'registry_number' => $this->text($v['rsbsaNumber'] ?? '', 80, 'RSBSA number', true),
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
        $farm = [
            'farm_name' => $this->text($v['farmName'] ?? '', 150, 'Farm name', true),
            'location_description' => $this->text($v['locationDescription'] ?? '', 500, 'Location', false),
            'ownership_type' => $this->text($v['ownershipType'] ?? '', 80, 'Ownership type', false),
            'latitude' => $this->number($v['latitude'] ?? '', -90, 90, 'Latitude'),
            'longitude' => $this->number($v['longitude'] ?? '', -180, 180, 'Longitude'),
            'area_hectares' => $this->number($v['areaHectares'] ?? '', 0.0001, 100000, 'Area (hectares)'),
        ];
        if (($farm['latitude'] === null) !== ($farm['longitude'] === null)) {
            throw new InvalidArgumentException('Give both latitude and longitude, or neither.');
        }
        $display = trim(implode(' ', array_filter([$farmer['first_name'], $farmer['middle_name'], $farmer['last_name'], $farmer['suffix']])));
        $farmer['display_name'] = $display;
        return ['barangay' => $barangay, 'farmer' => $farmer, 'farm' => $farm, 'planting' => $this->planting($v, $farm['area_hectares'])];
    }

    private function plan(array $user, array $row, array $farmers, array $farms, array $plantings, array &$newFarmers, array &$newFarms, array &$newPlantings)
    {
        $registry = $row['farmer']['registry_number'];
        $registryKey = strtolower($registry);
        $barangay = $row['barangay'];
        $changes = [];
        $farmerUpdates = [];
        $existingFarmer = $farmers[$registryKey] ?? null;
        if ($existingFarmer) {
            if ((int) $existingFarmer['barangay_id'] !== (int) $barangay['id']) {
                throw new InvalidArgumentException("RSBSA {$registry} is registered in {$existingFarmer['barangay_name']}, not {$barangay['name']}. Transfers are done on the Farmers page.");
            }
            foreach ($row['farmer'] as $column => $value) {
                if ($column !== 'display_name' && $value !== null && (string) $existingFarmer[$column] !== (string) $value) {
                    $farmerUpdates[$column] = $value;
                }
            }
            $farmerAction = $farmerUpdates ? 'update' : 'unchanged';
            if ($farmerUpdates) $changes[] = 'Farmer: ' . implode(', ', array_keys($farmerUpdates));
        } elseif (isset($newFarmers[$registryKey])) {
            if ((int) $newFarmers[$registryKey]['barangay_id'] !== (int) $barangay['id']) {
                throw new InvalidArgumentException("RSBSA {$registry} appears earlier in this file with a different barangay.");
            }
            $farmerAction = 'unchanged';
        } else {
            $newFarmers[$registryKey] = $row['farmer'] + ['barangay_id' => (int) $barangay['id']];
            $farmerAction = 'new';
        }

        $farmName = $row['farm']['farm_name'];
        $existingFarm = $existingFarmer ? ($farms[$existingFarmer['id'] . '|' . strtolower($farmName)] ?? null) : null;
        $farmKey = $registryKey . '|' . strtolower($farmName);
        $farmUpdates = [];
        if ($existingFarm) {
            foreach ($row['farm'] as $column => $value) {
                if ($value === null || $column === 'farm_name') continue;
                // A parcel outline drawn on the map measures the area more
                // precisely than a typed figure, so the list does not replace it.
                if ($column === 'area_hectares' && !empty($existingFarm['boundary_geojson'])) continue;
                $current = $existingFarm[$column];
                $differs = is_float($value) ? ($current === null || abs((float) $current - $value) > 0.0000001) : (string) $current !== (string) $value;
                if ($differs) $farmUpdates[$column] = $value;
            }
            $farmAction = $farmUpdates ? 'update' : 'unchanged';
            if ($farmUpdates) $changes[] = 'Farm: ' . implode(', ', array_keys($farmUpdates));
        } elseif (isset($newFarms[$farmKey])) {
            $farmAction = 'unchanged';
        } else {
            $newFarms[$farmKey] = $row['farm'] + ['registry' => $registryKey, 'barangay_id' => (int) $barangay['id']];
            $farmAction = 'new';
        }

        $plantingAction = 'none';
        $planting = $row['planting'];
        if ($planting) {
            if ($planting['area'] === null && $existingFarm && $existingFarm['area_hectares'] !== null) {
                $planting['area'] = (float) $existingFarm['area_hectares'];
            }
            $plantingKey = $farmKey . '|' . $planting['type'] . '|' . $planting['date'] . '|' . $planting['commodityId'];
            $alreadySaved = $existingFarm && isset($plantings[$planting['type'] . '|' . $existingFarm['id'] . '|' . $planting['date'] . '|' . $planting['commodityId']]);
            if ($alreadySaved || isset($newPlantings[$plantingKey])) {
                $plantingAction = 'unchanged';
            } else {
                $newPlantings[$plantingKey] = $planting + ['farmKey' => $farmKey, 'registry' => $registryKey, 'barangay_id' => (int) $barangay['id']];
                $plantingAction = 'new';
            }
        }

        return [
            'farmerAction' => $farmerAction, 'farmerUpdates' => $farmerUpdates, 'existingFarmer' => $existingFarmer,
            'farmAction' => $farmAction, 'farmUpdates' => $farmUpdates, 'existingFarm' => $existingFarm,
            'plantingAction' => $plantingAction, 'changes' => $changes, 'barangayId' => (int) $barangay['id'],
        ];
    }

    /** Saves everything in one transaction with multi-row inserts. */
    private function write(array $user, array $plans, array $newFarmers, array $newFarms, array $newPlantings)
    {
        $userId = (int) $user['id'];
        $role = $user['role_slug'];
        $audit = [];
        $this->db->transaction();
        try {
            // New farmers, then their ids by registry number.
            $this->insert_many('farmers',
                ['barangay_id', 'registry_number', 'first_name', 'middle_name', 'last_name', 'suffix', 'sex', 'birth_date', 'phone', 'address', 'primary_livelihood', 'is_active', 'created_by', 'updated_by'],
                array_map(static function ($f) use ($userId) {
                    return [$f['barangay_id'], $f['registry_number'], $f['first_name'], $f['middle_name'], $f['last_name'], $f['suffix'], $f['sex'], $f['birth_date'], $f['phone'], $f['address'], $f['primary_livelihood'], 1, $userId, $userId];
                }, array_values($newFarmers)));
            $farmerIds = [];
            $neededRegistries = array_values(array_unique(array_merge(array_keys($newFarmers), array_column($newFarms, 'registry'), array_column($newPlantings, 'registry'))));
            foreach ($this->select_in('SELECT id, registry_number FROM farmers WHERE deleted_at IS NULL AND registry_number IN (%s)', $neededRegistries) as $f) {
                $farmerIds[strtolower($f['registry_number'])] = (int) $f['id'];
            }
            foreach ($newFarmers as $key => $f) {
                $audit[] = [$userId, $role, $f['barangay_id'], 'import_create', 'farmers', $farmerIds[$key] ?? null, null, ['registry_number' => $f['registry_number'], 'source' => 'master_list']];
            }

            // Updates to existing farmers and farms (only rows that changed).
            foreach ($plans as $plan) {
                if ($plan['farmerUpdates']) {
                    $sets = implode(', ', array_map(static function ($column) { return $column . ' = ?'; }, array_keys($plan['farmerUpdates'])));
                    $this->db->raw('UPDATE farmers SET ' . $sets . ', updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?',
                        array_merge(array_values($plan['farmerUpdates']), [$userId, (int) $plan['existingFarmer']['id']]));
                    $audit[] = [$userId, $role, $plan['barangayId'], 'import_update', 'farmers', (int) $plan['existingFarmer']['id'], array_intersect_key($plan['existingFarmer'], $plan['farmerUpdates']), $plan['farmerUpdates']];
                }
                if ($plan['farmUpdates']) {
                    $sets = implode(', ', array_map(static function ($column) { return $column . ' = ?'; }, array_keys($plan['farmUpdates'])));
                    $this->db->raw('UPDATE farms SET ' . $sets . ', updated_at = UTC_TIMESTAMP() WHERE id = ?',
                        array_merge(array_values($plan['farmUpdates']), [(int) $plan['existingFarm']['id']]));
                    $audit[] = [$userId, $role, $plan['barangayId'], 'import_update', 'farms', (int) $plan['existingFarm']['id'], array_intersect_key($plan['existingFarm'], $plan['farmUpdates']), $plan['farmUpdates']];
                }
            }

            // New farms, then the ids of every farm the plantings need.
            $this->insert_many('farms',
                ['barangay_id', 'farmer_id', 'farm_name', 'location_description', 'latitude', 'longitude', 'area_hectares', 'ownership_type'],
                array_map(static function ($farm) use ($farmerIds) {
                    return [$farm['barangay_id'], $farmerIds[$farm['registry']], $farm['farm_name'], $farm['location_description'], $farm['latitude'], $farm['longitude'], $farm['area_hectares'], $farm['ownership_type']];
                }, array_values($newFarms)));
            $farmIds = [];
            $byId = array_flip($farmerIds);
            foreach ($this->select_in('SELECT id, farmer_id, farm_name FROM farms WHERE deleted_at IS NULL AND farmer_id IN (%s)', array_values($farmerIds)) as $farm) {
                $farmIds[$byId[(int) $farm['farmer_id']] . '|' . strtolower($farm['farm_name'])] = (int) $farm['id'];
            }
            foreach ($newFarms as $key => $farm) {
                $audit[] = [$userId, $role, $farm['barangay_id'], 'import_create', 'farms', $farmIds[$key] ?? null, null, ['farm_name' => $farm['farm_name'], 'source' => 'master_list']];
            }

            // New plantings; rice maturity comes from the variety's growth days.
            $rice = [];
            $crops = [];
            foreach ($newPlantings as $p) {
                $farmerId = $farmerIds[$p['registry']];
                $farmId = $farmIds[$p['farmKey']];
                if ($p['type'] === 'rice') {
                    $maturity = (new DateTimeImmutable($p['date']))->modify('+' . $p['growthDays'] . ' days')->format('Y-m-d');
                    $rice[] = [$p['barangay_id'], $farmerId, $farmId, $p['commodityId'], $p['date'], $maturity, $p['area'], $p['season'], 'Imported from master list.', $userId];
                } else {
                    $crops[] = [$p['barangay_id'], $farmerId, $farmId, $p['commodityId'], $p['date'], $p['expectedHarvest'], $p['area'], $p['season'], 'Imported from master list.', $userId];
                }
                $audit[] = [$userId, $role, $p['barangay_id'], 'import_create', $p['type'] === 'rice' ? 'rice_plantings' : 'crop_plantings', null, null, ['farm_id' => $farmId, 'planting_date' => $p['date'], 'source' => 'master_list']];
            }
            $this->insert_many('rice_plantings', ['barangay_id', 'farmer_id', 'farm_id', 'rice_variety_id', 'planting_date', 'expected_maturity_date', 'area_hectares', 'season', 'notes', 'created_by'], $rice);
            $this->insert_many('crop_plantings', ['barangay_id', 'farmer_id', 'farm_id', 'crop_type_id', 'planting_date', 'expected_harvest_date', 'area_hectares', 'season', 'notes', 'created_by'], $crops);

            // One audit row per created or updated record, written together.
            $ip = isset($_SERVER['REMOTE_ADDR']) ? substr($_SERVER['REMOTE_ADDR'], 0, 45) : null;
            $agent = isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 500) : null;
            $this->insert_many('audit_logs',
                ['user_id', 'role_slug', 'barangay_id', 'action', 'module', 'record_id', 'old_values', 'new_values', 'ip_address', 'user_agent'],
                array_map(static function ($a) use ($ip, $agent) {
                    return [$a[0], $a[1], $a[2], $a[3], $a[4], $a[5] === null ? null : (string) $a[5],
                        $a[6] === null ? null : json_encode($a[6]), $a[7] === null ? null : json_encode($a[7]), $ip, $agent];
                }, $audit));
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->roll_back();
            if ($exception instanceof PDOException && (string) $exception->getCode() === '23000') {
                throw new InvalidArgumentException('The import was not saved: a record with the same unique value already exists. Preview the file again.');
            }
            throw $exception;
        }
    }

    private function insert_many($table, array $columns, array $rows)
    {
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $placeholders = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
            $this->db->raw(
                'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES ' . implode(', ', array_fill(0, count($chunk), $placeholders)),
                array_merge(...array_map('array_values', $chunk))
            );
        }
    }

    private function select_in($sql, array $values)
    {
        $values = array_values(array_unique($values));
        $rows = [];
        foreach (array_chunk($values, 500) as $chunk) {
            $rows = array_merge($rows, $this->db->raw(sprintf($sql, implode(', ', array_fill(0, count($chunk), '?'))), $chunk)->fetchAll(PDO::FETCH_ASSOC));
        }
        return $rows;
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
