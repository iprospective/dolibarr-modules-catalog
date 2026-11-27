<?php
// Fictional module for tests: literal right indexes, conditional depends, dynamic values.
class modAcmeStock extends DolibarrModules
{
	public function __construct($db)
	{
		global $langs;
		$this->numero = 990002;
		$this->family = 'products';
		$this->description = $langs->trans('AcmeStockDesc');
		$this->editor_name = 'Acme '.'Example';
		$this->version = 'development';
		$this->depends = array('always1' => 'modAcmeBase', 'FR' => 'modProduct', 'alt' => array('modStock', 'modExpedition'));
		$this->conflictwith = array('modOldStock');
		$this->module_parts = array('hooks' => array('stockproductcard'), 'css' => array('/acmestock/css/a.css'));
		$this->rights[1][0] = 990021;
		$this->rights[1][1] = 'Read stock';
		$this->rights[2][0] = 990022;
		$this->rights[2][1] = 'Move stock';
		if (isModEnabled('x')) { $this->rights[3][1] = 'Conditional'; }
	}
}
