<?php
defined('PREVENT_DIRECT_ACCESS') OR exit('No direct script access allowed');

require_once APP_DIR . 'libraries/Audit_logger.php';

/**
 * Map-driven field work: one farm's full picture for the map side panel,
 * parcel outlines drawn on the map, and the rice stage estimate.
 */
class Field_operations_model extends Model
{
    // Share of the variety's growth duration at which each stage begins.
    // An estimate for planning; field monitoring reports confirm the stage.
    const STAGE_STARTS = [
        [1, 'Seedling', 0.00],
        [2, 'Tillering', 0.15],
        [3, 'Booting', 0.40],
        [4, 'Heading', 0.55],
        [5, 'Ripening', 0.70],
        [6, 'Harvest', 1.00],
    ];

    public function __construct()
    {
        parent::__construct();
        lava_instance()->call->database();
    }

    /** Estimated growth stage of a rice planting on a given day (Asia/Manila). */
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
        if ($elapsed < 0) {
            return ['id' => null, 'name' => 'Not yet planted', 'progress' => 0, 'daysToMaturity' => $duration - $elapsed];
        }
        $fraction = $elapsed / $duration;
        $stage = self::STAGE_STARTS[0];
        foreach (self::STAGE_STARTS as $candidate) {
            if ($fraction >= $candidate[2]) {
                $stage = $candidate;
            }
        }
        return [
            'id' => $stage[0],
            'name' => $stage[0] === 6 ? 'Ready for harvest' : $stage[1],
            'progress' => (int) min(100, round($fraction * 100)),
            'daysToMaturity' => $duration - $elapsed,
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
