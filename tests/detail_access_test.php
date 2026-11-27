<?php
/** Exercise the owned controller with synthetic native models and a scoped catalogue. */
error_reporting(E_ALL);
set_error_handler(static function ($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) { return false; }
	throw new ErrorException($message, 0, $severity, $file, $line);
});
define('pInteger', 1);
define('pString', 2);
define('__CA_ACL_READONLY_ACCESS__', 1);
$temp = sys_get_temp_dir().'/kcl-detail-test-'.bin2hex(random_bytes(8));
$directories = ['Media', 'controllers', 'helpers', 'Parsers'];
$bootstrap = ['BaseSearchController.php', 'MediaContentLocationIndexer.php', 'Media/MediaViewerManager.php',
	'ApplicationPluginManager.php', 'controllers/FindController.php', 'helpers/printHelpers.php',
	'helpers/exportHelpers.php', 'Parsers/ZipStream.php'];
mkdir($temp, 0700);
register_shutdown_function(static function () use ($temp, $bootstrap, $directories) {
	foreach ($bootstrap as $file) { unlink($temp.'/'.$file); }
	foreach ($directories as $directory) { rmdir($temp.'/'.$directory); }
	rmdir($temp);
});
foreach ($directories as $directory) { mkdir($temp.'/'.$directory, 0700); }
foreach ($bootstrap as $file) { file_put_contents($temp.'/'.$file, '<?php'); }
define('__CA_LIB_DIR__', $temp);
define('__CA_APP_DIR__', $temp);

function detailCheck(bool $condition, string $message): void {
	if (!$condition) { throw new RuntimeException($message); }
}
class DetailRows {
	private ?array $row = null;
	function __construct(private array $rows) {}
	function nextRow() { return (bool)($this->row = array_shift($this->rows)); }
	function getRow() { return $this->row; }
	function get($key) { return $this->row[$key]; }
}
class DetailData {
	function query($sql, $params) {
		if (str_contains($sql, 'WHERE idno =')) {
			detailCheck($params === ['kcl'], 'Expected KCL root lookup.');
			return new DetailRows([['collection_id'=>1, 'parent_id'=>null, 'hier_collection_id'=>1]]);
		}
		$ids = str_contains($sql, 'representation_id scope_id') ? [100, 101] : [10, 11];
		return new DetailRows(array_map(static fn($id) => ['scope_id'=>$id], array_intersect($ids, $params[1])));
	}
}
class DetailConfig {
	function get($key) { return $key === 'tadl_catalogue_root_idno' ? 'kcl' : null; }
}
class DetailRequest {
	public DetailConfig $config;
	public object $user;
	function __construct(public array $params, public ?string $deniedBundle) {
		$this->config = new DetailConfig();
		$this->user = new stdClass();
	}
	function getParameter($name, $type) { return $this->params[$name] ?? null; }
	function getActionExtra() { return $this->params['action_extra'] ?? ''; }
	function getViewsDirectoryPath() { return '/synthetic'; }
}
class DetailResponse {
	public int $status = 200;
	public array $headers = [];
	public string $body = '';
	function addHeader($name, $value) { $this->headers[$name] = $value; }
	function setHTTPResponseCode($status, $text) { $this->status = $status; }
	function addContent($value) { $this->body .= $value; }
}
class View {
	public array $values = [];
	function setVar($key, $value) { $this->values[$key] = $value; }
	function render($file) { return $file.' '.basename($this->values['archive_path']); }
}
class FindController {
	protected array $opa_access_values = [1];
	public View $view;
	public DetailRequest $request;
	public DetailResponse $response;
	public string $rendered = '';
	function render($file, $direct = false) { $this->rendered = $file; }
}
class DetailRecord {
	function __construct(private string $table, protected int $id = 0) {}
	function tableName() { return $this->table; }
	function getPrimaryKey() { return $this->id; }
	function getDb() { return new DetailData(); }
	function load($id) { return (bool)($this->id = (int)$id); }
	function getTypeID() { return 1; }
	function get($field) { return ['deleted'=>0, 'access'=>1, 'idno'=>'synthetic'][$field]; }
	function isReadable($request, $bundle) { return $bundle !== $request->deniedBundle; }
	function checkACLAccessForUser($user) { return $this->id === ($user->deniedACL ?? null) ? 0 : 1; }
	function getRepresentationIDs($options) { return $this->id === 10 ? [100=>true, 200=>false] : [101=>true]; }
}
class ca_object_representations extends DetailRecord {
	function __construct(int $id) { parent::__construct('ca_object_representations', $id); }
	function getMediaInfo($field, $version = null, $property = null) {
		return $property === 'MIMETYPE' ? 'application/pdf' : ['EXTENSION'=>'pdf', 'ORIGINAL_FILENAME'=>'issue.pdf'];
	}
	function getMediaVersions($field) { return ['original', 'preview']; }
	function getMediaPath($field, $version) { return __FILE__; }
}
class ca_attribute_values {
	function __construct(private int $id) {}
	function getPrimaryKey() { return $this->id; }
	function get($field) { return ['attribute_id'=>1, 'element_id'=>$this->id, 'value_longtext2'=>'example.pdf'][$field]; }
	function useBlobAsFileField($use) {}
	function useBlobAsMediaField($use) {}
	function getFilePath($field) { return __FILE__; }
	function getMediaVersions($field) { return ['original']; }
	function getMediaPath($field, $version) { return __FILE__; }
}
class ca_attributes {
	function __construct(private int $id) {}
	function getPrimaryKey() { return $this->id; }
	function get($field) { return ['table_num'=>57, 'row_id'=>10, 'element_id'=>1][$field]; }
}
class ca_metadata_elements {
	function __construct(private int $id) {}
	function get($field) { return ['element_code'=>'sample_file', 'datatype'=>$this->id === 2 ? 16 : 15][$field]; }
}
class Datamodel {
	static function getInstance($table, $cached = false) { return new DetailRecord($table); }
	static function getInstanceByTableName($table, $cached = false) { return new DetailRecord($table); }
	static function getTableName($number) { return $number === 57 ? 'ca_objects' : null; }
}
class AssetLoadManager { static function register($name) {} }
function caGetSearchConfig() { return new DetailConfig(); }
function _t($message) { return $message; }
function caGetDetailForType($table, $type) { return 'objects'; }
function caObjectsDisplayDownloadLink($request, $owner = null, $representation = null) { return true; }
function caGetAvailableDownloadVersions($request, $mime) { return ['original']; }
function caGetRepresentationDownloadFileName($table, $values) { return 'issue.pdf'; }
function caEmbedMediaMetadataIntoFile($representation, $version) { return null; }
function caACLIsEnabled($record, $options) { return $options === ['forPawtucket'=>true]; }
require dirname(__DIR__).'/controllers/DetailController.php';
class DetailFixture extends DetailController {
	function __construct(array $params, array $allow, ?string $deniedBundle, ?int $deniedACL) {
		$this->request = new DetailRequest($params, $deniedBundle);
		$this->request->user->deniedACL = $deniedACL;
		$this->response = new DetailResponse();
		$this->view = new View();
		$this->opa_detail_types = ['objects'=>['table'=>'ca_objects', 'options'=>['allowDownloadForMetadataElements'=>$allow]]];
	}
}
function detailFixture(array $params = [], array $allow = [], ?string $deniedBundle = null, ?int $deniedACL = null): DetailFixture {
	return new DetailFixture($params + ['object_id'=>10, 'representation_id'=>100, 'value_id'=>1], $allow, $deniedBundle, $deniedACL);
}
function detailDenied(DetailFixture $fixture, string $method, array $arguments = []): void {
	$fixture->$method(...$arguments);
	detailCheck($fixture->response->status === 404 && $fixture->response->headers['Cache-Control'] === 'private, no-store'
		&& !$fixture->rendered && !$fixture->response->body, 'Denied request was rendered or was not a noncacheable 404.');
}

$fixture = detailFixture();
$fixture->DownloadRepresentation();
detailCheck($fixture->rendered === 'Details/object_representation_download_binary.php' && $fixture->view->values['version'] === 'original',
	'The allowed original issue must reach the existing native delivery view.');
detailDenied(detailFixture(['representation_id'=>101]), 'DownloadRepresentation'); // Different in-scope owner.
detailDenied(detailFixture(['representation_id'=>200]), 'DownloadRepresentation'); // Attached but outside KCL scope.
detailDenied(detailFixture(['version'=>'preview']), 'DownloadRepresentation');
detailDenied(detailFixture([], [], 'media'), 'DownloadRepresentation');
detailDenied(detailFixture([], [], null, 100), 'DownloadRepresentation');
detailDenied(detailFixture([], [], null, 10), 'DownloadRepresentation');
foreach (['DownloadAttributeFile', 'DownloadAttributeMedia', 'DownloadVTT', 'ShareForm', 'SendShare', 'CommentForm',
	'GetAnnotations', 'GetTimebasedRepresentationAnnotationList'] as $method) {
	detailDenied(detailFixture(), $method);
}
detailDenied(detailFixture(['action_extra'=>'DownloadAttributeFile']), '__call', ['objects', []]);
detailDenied(detailFixture(['table'=>'ca_collections'], ['sample_file']), 'DownloadAttributeFile');
detailDenied(detailFixture([], ['sample_file'], 'sample_file'), 'DownloadAttributeFile');
detailDenied(detailFixture([], ['sample_file']), 'DownloadAttributeMedia');
foreach (['DownloadAttributeFile'=>1, 'DownloadAttributeMedia'=>2] as $method => $id) {
	$fixture = detailFixture(['value_id'=>$id], ['sample_file']);
	$fixture->$method();
	detailCheck(str_starts_with($fixture->response->body, 'download_file_binary.php '), 'A readable allowed metadata field did not reach the native view.');
}
echo "KCL detail access passed: native downloads, attachment/scope, ACL, disabled features and metadata allowlist.\n";
