<?php
class modProduct extends DolibarrModules
{
	public function __construct($db)
	{
		$this->numero = 50;
		$this->family = "products";
		$this->version = 'dolibarr';
		$this->depends = array();
		$this->requiredby = array("modStock");
	}
}
