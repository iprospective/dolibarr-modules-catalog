<?php
// Fictional module for tests.
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

class modAcmeBase extends DolibarrModules
{
	public function __construct($db)
	{
		global $langs, $conf;
		$this->db = $db;
		$this->numero = 990001;
		$this->rights_class = 'acmebase';
		$this->family = "Acme";
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = "AcmeBaseDescription";
		$this->editor_name = 'Acme Example';
		$this->editor_url = 'https://acme.example';
		$this->version = '1.0.0';
		$this->module_parts = array('triggers' => 1, 'hooks' => array('data' => array('thirdpartycard', 'productcard'), 'entity' => '0'));
		$this->depends = array();
		$this->requiredby = array('modAcmeStock');
		$this->conflictwith = array();
		$this->phpmin = array(7, 4);
		$this->need_dolibarr_version = array(16, -3);
		$this->rights = array();
		$r = 0;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Read';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Write';
		$r++;
	}
}
