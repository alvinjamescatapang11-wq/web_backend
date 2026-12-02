<?php

class add_farm_boundaries
{
    private $_lava;

    public function __construct()
    {
        $this->_lava = lava_instance();
        $this->_lava->call->database();
    }

    public function up()
    {
        $db = $this->_lava->db;

        // A parcel outline drawn on the farm map, stored as a GeoJSON Polygon.
        $boundaryColumn = (int) $db->raw(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            ['farms', 'boundary_geojson']
        )->fetchColumn();
        if ($boundaryColumn === 0) {
            $db->raw('ALTER TABLE farms ADD COLUMN boundary_geojson MEDIUMTEXT NULL AFTER longitude');
        }

        // Lets a harvest find its season's production summary quickly.
        $productionIndex = (int) $db->raw(
            'SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ? AND INDEX_NAME = ?',
            ['production', 'idx_production_farm_season']
        )->fetchColumn();
        if ($productionIndex === 0) {
            $db->raw('ALTER TABLE production ADD INDEX idx_production_farm_season (farm_id, production_year, season)');
        }
    }

    public function down()
    {
        $db = $this->_lava->db;
        $db->raw('ALTER TABLE production DROP INDEX idx_production_farm_season');
        $db->raw('ALTER TABLE farms DROP COLUMN boundary_geojson');
    }
}
