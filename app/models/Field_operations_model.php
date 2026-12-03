<?php
defined('PREVENT_DIRECT_ACCESS') OR exit('No direct script access allowed');

require_once APP_DIR . 'libraries/Audit_logger.php';

/**
 * Map-driven field work: one farm's full picture for the map side panel,
 * parcel outlines drawn on the map, and the rice stage estimate.
 */
class Field_operations_model extends Model
{
    public function __construct()
    {
        parent::__construct();
        lava_instance()->call->database();
    }

    // Rice stages, matching the rice_stages reference table.
    const STAGE_NAMES = [1 => 'Seedling', 2 => 'Tillering', 3 => 'Booting', 4 => 'Heading', 5 => 'Ripening', 6 => 'Ready for harvest'];

    /**
     * Day (counted from planting) on which each stage begins, for a variety
     * with the given growth duration. Across varieties the reproductive phase
     * (panicle forming to flowering) takes about 35 days and ripening about
     * 30 days (IRRI / PhilRice); only the vegetative phase is longer or shorter
     * with the variety. So the later stages are counted back from maturity.
     */
    public static function rice_stage_days($duration)
    {
        $d = max(30, (int) $duration);
        $tillering = min(21, (int) floor($d * 0.18));
        $booting = max($tillering + 1, $d - 65);
        $heading = max($booting + 1, $d - 30);
        $ripening = max($heading + 1, $d - 20);
        return [1 => 0, 2 => $tillering, 3 => $booting, 4 => $heading, 5 => $ripening, 6 => $d];
    }

    /**
     * Estimated growth stage of a rice planting on a given day (Asia/Manila):
     * the day count, the current and next stage, and the date each stage
     * begins. An estimate for planning; field monitoring reports confirm it.
     */
    public static function estimate_rice_stage($plantingDate, $maturityDate, $today = null)
    {
        if (!$plantingDate || !$maturityDate) {
            return null;
        }
        $zone = new DateTimeZone('Asia/Manila');
        $start = new DateTimeImmutable($plantingDate, $zone);
        $end = new DateTimeImmutable($maturityDate, $zone);
        $now = $today ? new DateTimeImmutable($today, $zone) : new DateTimeImmutable('today', $zone);
        $duration = max(1, (int) $start->diff($end)->format('%r%a'));
        $elapsed = (int) $start->diff($now)->format('%r%a');

        $timeline = [];
        foreach (self::rice_stage_days($duration) as $id => $day) {
            $timeline[] = [
                'id' => $id,
                'name' => self::STAGE_NAMES[$id],
                'startDay' => $day,
                'date' => $start->modify('+' . $day . ' days')->format('Y-m-d'),
            ];
        }
        $current = 0;
        foreach ($timeline as $index => $stage) {
            if ($elapsed >= $stage['startDay']) {
                $current = $index + 1;
            }
        }
        $next = $timeline[$current] ?? null;
        if ($next) {
            $next['inDays'] = $next['startDay'] - $elapsed;
        }

        return [
            'id' => $current ?: null,
            'name' => $current ? self::STAGE_NAMES[$current] : 'Not yet planted',
            'progress' => (int) max(0, min(100, round($elapsed / $duration * 100))),
            'day' => max(0, $elapsed),
            'totalDays' => $duration,
            'daysToMaturity' => $duration - $elapsed,
            'next' => $next,
            'timeline' => $timeline,
        ];
    }

    public function farm_summary(array $user, $farmId)
    {
        [$scope, $params] = $this->scope($user, 'farms');
        $farm = $this->db->raw(
            'SELECT farms.id, farms.barangay_id, farms.farmer_id, farms.farm_name,
                    farms.location_description, farms.latitude, farms.longitude,
                    farms.boundary_geojson, farms.area_hectares, farms.ownership_type,
                    barangays.name AS barangay_name,
                    farmers.registry_number, farmers.first_name, farmers.middle_name,
                    farmers.last_name, farmers.suffix, farmers.phone, farmers.primary_livelihood
             FROM farms
             INNER JOIN farmers ON farmers.id = farms.farmer_id AND farmers.deleted_at IS NULL
             INNER JOIN barangays ON barangays.id = farms.barangay_id
             WHERE farms.id = ? AND farms.deleted_at IS NULL'
             . ($scope ? ' AND ' . implode(' AND ', $scope) : '') . ' LIMIT 1',
            array_merge([(int) $farmId], $params)
        )->fetch(PDO::FETCH_ASSOC);
        if (!$farm) {
            return null;
        }
        $id = (int) $farm['id'];

        $rice = $this->db->raw(
            'SELECT rice_plantings.id, rice_plantings.rice_variety_id, rice_varieties.name AS variety_name,
                    rice_plantings.planting_date, rice_plantings.expected_maturity_date,
                    rice_plantings.area_hectares, rice_plantings.season, rice_plantings.status,
                    (SELECT CONCAT(rice_stages.name, \'|\', rice_monitoring_submissions.status, \'|\', rice_monitoring_submissions.observed_on)
                     FROM rice_monitoring_submissions
                     INNER JOIN rice_stages ON rice_stages.id = rice_monitoring_submissions.rice_stage_id
                     WHERE rice_monitoring_submissions.rice_planting_id = rice_plantings.id
                     ORDER BY rice_monitoring_submissions.observed_on DESC, rice_monitoring_submissions.id DESC
                     LIMIT 1) AS latest_report,
                    (SELECT COUNT(*) FROM harvests
                     WHERE harvests.rice_planting_id = rice_plantings.id AND harvests.deleted_at IS NULL) AS harvest_count
             FROM rice_plantings
             INNER JOIN rice_varieties ON rice_varieties.id = rice_plantings.rice_variety_id
             WHERE rice_plantings.farm_id = ? AND rice_plantings.deleted_at IS NULL
             ORDER BY rice_plantings.planting_date DESC LIMIT 6',
            [$id]
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rice as &$planting) {
            $planting['estimated_stage'] = (int) $planting['harvest_count'] > 0
                ? ['id' => 6, 'name' => 'Harvested', 'progress' => 100, 'daysToMaturity' => 0]
                : self::estimate_rice_stage($planting['planting_date'], $planting['expected_maturity_date']);
            $report = $planting['latest_report'] ? explode('|', $planting['latest_report']) : null;
            $planting['latest_report'] = $report ? ['stage' => $report[0], 'status' => $report[1], 'observedOn' => $report[2]] : null;
        }
        unset($planting);

        $crops = $this->db->raw(
            'SELECT crop_plantings.id, crop_plantings.crop_type_id, crop_types.name AS crop_name,
                    crop_plantings.planting_date, crop_plantings.expected_harvest_date,
                    crop_plantings.area_hectares, crop_plantings.season, crop_plantings.status,
                    (SELECT COUNT(*) FROM harvests
                     WHERE harvests.crop_planting_id = crop_plantings.id AND harvests.deleted_at IS NULL) AS harvest_count
             FROM crop_plantings
             INNER JOIN crop_types ON crop_types.id = crop_plantings.crop_type_id
             WHERE crop_plantings.farm_id = ? AND crop_plantings.deleted_at IS NULL
             ORDER BY crop_plantings.planting_date DESC LIMIT 8',
            [$id]
        )->fetchAll(PDO::FETCH_ASSOC);

        $livestock = $this->db->raw(
            'SELECT livestock.id, livestock_categories.name AS category_name, livestock.quantity,
                    livestock.acquired_on, livestock.notes,
                    (SELECT CONCAT(h.record_type, \'|\', h.next_due_on)
                     FROM livestock_health_records h
                     WHERE h.livestock_id = livestock.id AND h.next_due_on IS NOT NULL
                     ORDER BY h.next_due_on DESC LIMIT 1) AS next_due
             FROM livestock
             INNER JOIN livestock_categories ON livestock_categories.id = livestock.livestock_category_id
             WHERE livestock.farm_id = ? AND livestock.deleted_at IS NULL
             ORDER BY livestock_categories.name',
            [$id]
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($livestock as &$herd) {
            $due = $herd['next_due'] ? explode('|', $herd['next_due']) : null;
            $herd['next_due'] = $due ? ['recordType' => $due[0], 'date' => $due[1]] : null;
        }
        unset($herd);

        $harvests = $this->db->raw(
            'SELECT harvests.id, harvests.harvested_on, harvests.quantity, harvests.unit,
                    COALESCE(crop_types.name, rice_varieties.name, production_crops.name, production_rice.name) AS commodity
             FROM harvests
             LEFT JOIN crop_plantings ON crop_plantings.id = harvests.crop_planting_id
             LEFT JOIN crop_types ON crop_types.id = crop_plantings.crop_type_id
             LEFT JOIN rice_plantings ON rice_plantings.id = harvests.rice_planting_id
             LEFT JOIN rice_varieties ON rice_varieties.id = rice_plantings.rice_variety_id
             LEFT JOIN production ON production.id = harvests.production_id
             LEFT JOIN crop_types AS production_crops ON production_crops.id = production.crop_type_id
             LEFT JOIN rice_varieties AS production_rice ON production_rice.id = production.rice_variety_id
             WHERE harvests.farm_id = ? AND harvests.deleted_at IS NULL
             ORDER BY harvests.harvested_on DESC, harvests.id DESC LIMIT 6',
            [$id]
        )->fetchAll(PDO::FETCH_ASSOC);

        $production = $this->db->raw(
            'SELECT production_year AS year, unit, SUM(total_quantity) AS quantity
             FROM production WHERE farm_id = ?
             GROUP BY production_year, unit ORDER BY production_year',
            [$id]
        )->fetchAll(PDO::FETCH_ASSOC);

        $farm['boundary'] = $farm['boundary_geojson'] ? json_decode($farm['boundary_geojson'], true) : null;
        unset($farm['boundary_geojson']);
        $farm['farmer_name'] = trim(implode(' ', array_filter([$farm['first_name'], $farm['middle_name'], $farm['last_name'], $farm['suffix']])));

        return [
            'farm' => $farm,
            'ricePlantings' => $rice,
            'cropPlantings' => $crops,
            'livestock' => $livestock,
            'harvests' => $harvests,
            'productionByYear' => $production,
        ];
    }

    /**
     * Saves a parcel outline ([[lat, lng], ...]) and sets the farm's area
     * from it. A null outline clears it and keeps the recorded area.
     */
    public function update_boundary(array $user, $farmId, $ring)
    {
        [$scope, $params] = $this->scope($user, 'farms');
        $farm = $this->db->raw(
            'SELECT id, barangay_id, area_hectares, latitude, longitude FROM farms
             WHERE id = ? AND deleted_at IS NULL'
             . ($scope ? ' AND ' . implode(' AND ', $scope) : '') . ' LIMIT 1',
            array_merge([(int) $farmId], $params)
        )->fetch(PDO::FETCH_ASSOC);
        if (!$farm) {
            return null;
        }

        $geojson = null;
        $hectares = $farm['area_hectares'] === null ? null : (float) $farm['area_hectares'];
        $latitude = $farm['latitude'];
        $longitude = $farm['longitude'];
        if ($ring !== null) {
            $hectares = round(self::ring_area_hectares($ring), 4);
            if ($hectares <= 0 || $hectares > 5000) {
                throw new InvalidArgumentException('The outline must enclose an area between 0 and 5,000 hectares.');
            }
            $coordinates = array_map(static function ($point) {
                return [round((float) $point[1], 7), round((float) $point[0], 7)];
            }, $ring);
            $coordinates[] = $coordinates[0];
            $geojson = json_encode(['type' => 'Polygon', 'coordinates' => [$coordinates]]);
            if ($latitude === null || $longitude === null) {
                $latitude = round(array_sum(array_column($ring, 0)) / count($ring), 7);
                $longitude = round(array_sum(array_column($ring, 1)) / count($ring), 7);
            }
        }

        $this->db->transaction();
        try {
            $this->db->raw(
                'UPDATE farms SET boundary_geojson = ?, area_hectares = ?, latitude = ?, longitude = ?,
                        updated_at = UTC_TIMESTAMP()
                 WHERE id = ? AND deleted_at IS NULL',
                [$geojson, $hectares, $latitude, $longitude, (int) $farmId]
            );
            (new Audit_logger($this->db))->record(
                (int) $user['id'], $user['role_slug'], (int) $farm['barangay_id'],
                $ring === null ? 'boundary_cleared' : 'boundary_updated', 'farms', (int) $farmId,
                ['area_hectares' => $farm['area_hectares']],
                ['area_hectares' => $hectares, 'points' => $ring === null ? 0 : count($ring)]
            );
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->roll_back();
            throw $exception;
        }
        return ['id' => (int) $farmId, 'areaHectares' => $hectares, 'boundary' => $geojson ? json_decode($geojson, true) : null];
    }

    /** Farms (with farmer and area) for a batch action, limited to the user's scope. */
    public function farms_for_batch(array $user, array $farmIds)
    {
        if (!$farmIds) {
            return [];
        }
        [$scope, $params] = $this->scope($user, 'farms');
        $placeholders = implode(',', array_fill(0, count($farmIds), '?'));
        return $this->db->raw(
            'SELECT farms.id, farms.farmer_id, farms.barangay_id, farms.area_hectares, farms.farm_name
             FROM farms
             INNER JOIN farmers ON farmers.id = farms.farmer_id
                AND farmers.is_active = 1 AND farmers.deleted_at IS NULL
             WHERE farms.deleted_at IS NULL AND farms.id IN (' . $placeholders . ')'
             . ($scope ? ' AND ' . implode(' AND ', $scope) : ''),
            array_merge(array_map('intval', $farmIds), $params)
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function planting_exists($type, $farmId, $plantingDate, $commodityId)
    {
        $sql = $type === 'rice'
            ? 'SELECT id FROM rice_plantings WHERE farm_id = ? AND planting_date = ? AND rice_variety_id = ? AND deleted_at IS NULL LIMIT 1'
            : 'SELECT id FROM crop_plantings WHERE farm_id = ? AND planting_date = ? AND crop_type_id = ? AND deleted_at IS NULL LIMIT 1';
        return (bool) $this->db->raw($sql, [(int) $farmId, $plantingDate, (int) $commodityId])->fetchColumn();
    }

    /** "Dry season 2026-2027" -> "Dry season 2027-2028"; "Wet season 2026" -> "Wet season 2027". */
    public static function next_season($season)
    {
        if (!preg_match('/^(Dry|Wet) season (\d{4})(?:-(\d{4}))?$/i', trim((string) $season), $m)) {
            return null;
        }
        $label = ucfirst(strtolower($m[1])) . ' season ' . ((int) $m[2] + 1);
        return isset($m[3]) && $m[3] !== '' ? $label . '-' . ((int) $m[3] + 1) : $label;
    }

    /** Seasons that have plantings in the user's scope, newest first, with counts. */
    public function planting_seasons(array $user)
    {
        [$riceScope, $riceParams] = $this->scope($user, 'rice_plantings');
        [$cropScope, $cropParams] = $this->scope($user, 'crop_plantings');
        $rows = $this->db->raw(
            'SELECT season, SUM(rice) AS rice, SUM(crop) AS crop FROM (
                SELECT season, COUNT(*) AS rice, 0 AS crop FROM rice_plantings
                WHERE deleted_at IS NULL AND season IS NOT NULL' . ($riceScope ? ' AND ' . implode(' AND ', $riceScope) : '') . '
                GROUP BY season
                UNION ALL
                SELECT season, 0, COUNT(*) FROM crop_plantings
                WHERE deleted_at IS NULL AND season IS NOT NULL' . ($cropScope ? ' AND ' . implode(' AND ', $cropScope) : '') . '
                GROUP BY season
             ) seasons GROUP BY season',
            array_merge($riceParams, $cropParams)
        )->fetchAll(PDO::FETCH_ASSOC);
        $seasons = [];
        foreach ($rows as $row) {
            $seasons[] = [
                'season' => $row['season'],
                'nextSeason' => self::next_season($row['season']),
                'ricePlantings' => (int) $row['rice'],
                'cropPlantings' => (int) $row['crop'],
            ];
        }
        usort($seasons, static function ($a, $b) {
            preg_match('/(\d{4})/', $a['season'], $ya);
            preg_match('/(\d{4})/', $b['season'], $yb);
            return [(int) ($yb[1] ?? 0), $b['season']] <=> [(int) ($ya[1] ?? 0), $a['season']];
        });
        return $seasons;
    }

    /**
     * Copies a season's rice and crop plantings to the same season next year:
     * same farm, variety or crop and day of the year, with maturity recalculated.
     * Farms that already have a planting of that kind in the new season are
     * skipped. Without $commit nothing is saved and the plan is returned.
     */
    public function copy_season(array $user, $fromSeason, $barangayId, $commit)
    {
        $toSeason = self::next_season($fromSeason);
        if ($toSeason === null) {
            throw new InvalidArgumentException('Only seasons named like "Dry season 2026-2027" or "Wet season 2026" can be copied.');
        }
        $plans = [];
        $skipped = [];
        foreach (['rice', 'crop'] as $type) {
            $table = $type === 'rice' ? 'rice_plantings' : 'crop_plantings';
            [$scope, $params] = $this->scope($user, $table);
            $where = [$table . '.deleted_at IS NULL', $table . '.season = ?', 'farms.deleted_at IS NULL',
                'farmers.is_active = 1', 'farmers.deleted_at IS NULL'];
            $values = [$fromSeason];
            if ($barangayId) {
                $where[] = $table . '.barangay_id = ?';
                $values[] = (int) $barangayId;
            }
            $commodity = $type === 'rice'
                ? 'rice_varieties.name AS commodity, rice_varieties.growth_duration_days AS growth_days, rice_varieties.is_active AS commodity_active, rice_varieties.is_sample AS commodity_sample, ' . $table . '.rice_variety_id AS commodity_id, NULL AS expected_harvest_date'
                : 'crop_types.name AS commodity, NULL AS growth_days, crop_types.is_active AS commodity_active, crop_types.is_sample AS commodity_sample, ' . $table . '.crop_type_id AS commodity_id, ' . $table . '.expected_harvest_date';
            $join = $type === 'rice'
                ? 'INNER JOIN rice_varieties ON rice_varieties.id = rice_plantings.rice_variety_id'
                : 'INNER JOIN crop_types ON crop_types.id = crop_plantings.crop_type_id';
            $rows = $this->db->raw(
                'SELECT ' . $table . '.id, ' . $table . '.barangay_id, ' . $table . '.farmer_id, ' . $table . '.farm_id,
                        ' . $table . '.planting_date, ' . $table . '.area_hectares, farms.area_hectares AS farm_area,
                        farms.farm_name, barangays.name AS barangay_name,
                        CONCAT(farmers.first_name, \' \', farmers.last_name) AS farmer_name, ' . $commodity . '
                 FROM ' . $table . '
                 INNER JOIN farms ON farms.id = ' . $table . '.farm_id
                 INNER JOIN farmers ON farmers.id = ' . $table . '.farmer_id
                 INNER JOIN barangays ON barangays.id = ' . $table . '.barangay_id
                 ' . $join . '
                 WHERE ' . implode(' AND ', array_merge($where, $scope)) . '
                 ORDER BY barangays.name, farms.farm_name',
                array_merge($values, $params)
            )->fetchAll(PDO::FETCH_ASSOC);
            $already = [];
            if ($rows) {
                $farmIds = array_values(array_unique(array_map('intval', array_column($rows, 'farm_id'))));
                foreach ($this->db->raw(
                    'SELECT DISTINCT farm_id FROM ' . $table . ' WHERE deleted_at IS NULL AND season = ? AND farm_id IN ('
                    . implode(',', array_fill(0, count($farmIds), '?')) . ')',
                    array_merge([$toSeason], $farmIds)
                )->fetchAll(PDO::FETCH_COLUMN) as $farmId) {
                    $already[(int) $farmId] = true;
                }
            }
            foreach ($rows as $row) {
                $label = ['type' => $type, 'farm' => $row['farm_name'], 'farmer' => $row['farmer_name'], 'barangay' => $row['barangay_name'], 'commodity' => $row['commodity']];
                if (isset($already[(int) $row['farm_id']])) {
                    $skipped[] = $label + ['reason' => 'Already has a ' . $type . ' planting in ' . $toSeason . '.'];
                    continue;
                }
                if (!(int) $row['commodity_active'] || (int) $row['commodity_sample'] || ($type === 'rice' && !(int) $row['growth_days'])) {
                    $skipped[] = $label + ['reason' => 'The ' . ($type === 'rice' ? 'rice variety' : 'crop') . ' is no longer active.'];
                    continue;
                }
                $date = self::add_year($row['planting_date']);
                $plans[] = $label + [
                    'barangayId' => (int) $row['barangay_id'], 'farmerId' => (int) $row['farmer_id'], 'farmId' => (int) $row['farm_id'],
                    'commodityId' => (int) $row['commodity_id'], 'fromDate' => $row['planting_date'], 'plantingDate' => $date,
                    'maturityDate' => $type === 'rice' ? (new DateTimeImmutable($date))->modify('+' . (int) $row['growth_days'] . ' days')->format('Y-m-d') : null,
                    'expectedHarvestDate' => $type === 'crop' && $row['expected_harvest_date'] ? self::add_year($row['expected_harvest_date']) : null,
                    'area' => $row['farm_area'] !== null ? (float) $row['farm_area'] : ($row['area_hectares'] !== null ? (float) $row['area_hectares'] : null),
                ];
            }
        }

        if ($commit && $plans) {
            $userId = (int) $user['id'];
            $note = 'Copied from ' . $fromSeason . '.';
            $this->db->transaction();
            try {
                foreach (['rice', 'crop'] as $type) {
                    $rows = array_values(array_filter($plans, static function ($plan) use ($type) { return $plan['type'] === $type; }));
                    foreach (array_chunk($rows, 200) as $chunk) {
                        $values = [];
                        foreach ($chunk as $plan) {
                            array_push($values, $plan['barangayId'], $plan['farmerId'], $plan['farmId'], $plan['commodityId'], $plan['plantingDate'],
                                $type === 'rice' ? $plan['maturityDate'] : $plan['expectedHarvestDate'], $plan['area'], $toSeason, $note, $userId);
                        }
                        $columns = $type === 'rice'
                            ? '(barangay_id, farmer_id, farm_id, rice_variety_id, planting_date, expected_maturity_date, area_hectares, season, notes, created_by)'
                            : '(barangay_id, farmer_id, farm_id, crop_type_id, planting_date, expected_harvest_date, area_hectares, season, notes, created_by)';
                        $this->db->raw(
                            'INSERT INTO ' . ($type === 'rice' ? 'rice_plantings' : 'crop_plantings') . ' ' . $columns . ' VALUES '
                            . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')),
                            $values
                        );
                    }
                }
                (new Audit_logger($this->db))->record(
                    $userId, $user['role_slug'], $barangayId ? (int) $barangayId : ($user['barangay_id'] === null ? null : (int) $user['barangay_id']),
                    'copy_season', 'plantings', null,
                    ['season' => $fromSeason],
                    ['season' => $toSeason, 'created' => count($plans), 'skipped' => count($skipped)]
                );
                $this->db->commit();
            } catch (Throwable $exception) {
                $this->db->roll_back();
                throw $exception;
            }
        }

        return ['fromSeason' => $fromSeason, 'toSeason' => $toSeason, 'committed' => (bool) $commit, 'plantings' => $plans, 'skipped' => $skipped];
    }

    private static function add_year($date)
    {
        $value = new DateTimeImmutable($date);
        $next = $value->modify('+1 year');
        // Feb 29 has no match next year; use Feb 28.
        return $next->format('m-d') !== $value->format('m-d') ? $value->modify('last day of February next year')->format('Y-m-d') : $next->format('Y-m-d');
    }

    /** Area of a small lat/lng polygon in hectares (local equirectangular projection). */
    private static function ring_area_hectares(array $ring)
    {
        $radius = 6371008.8;
        $latitude0 = deg2rad(array_sum(array_column($ring, 0)) / count($ring));
        $points = array_map(static function ($point) use ($radius, $latitude0) {
            return [$radius * deg2rad((float) $point[1]) * cos($latitude0), $radius * deg2rad((float) $point[0])];
        }, $ring);
        $sum = 0.0;
        $count = count($points);
        for ($i = 0; $i < $count; $i++) {
            [$x1, $y1] = $points[$i];
            [$x2, $y2] = $points[($i + 1) % $count];
            $sum += $x1 * $y2 - $x2 * $y1;
        }
        return abs($sum) / 2 / 10000;
    }

    private function scope(array $user, $alias)
    {
        if ($user['role_slug'] === 'barangay_personnel') {
            return [[$alias . '.barangay_id = ?'], [(int) $user['barangay_id']]];
        }
        if ($user['role_slug'] === 'farmer') {
            return [[$alias . '.farmer_id = ?'], [(int) $user['farmer_id']]];
        }
        return [[], []];
    }
}
