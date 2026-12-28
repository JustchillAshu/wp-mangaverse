<?php
/** Authenticated, owner-scoped reading state. Cookie nonces/app passwords use WP core. */
namespace WP_Mangaverse\API\Endpoints;
use WP_Mangaverse\API\RestController;
use WP_Mangaverse\Core\Access;
use WP_Mangaverse\Database\Tables;
defined( 'ABSPATH' ) || exit;

final class UserState {
	public function register_routes(): void {
		$id = array( 'type'=>'integer', 'minimum'=>1, 'maximum'=>PHP_INT_MAX );
		$list = array( 'series_id'=>$id, 'page'=>array('type'=>'integer','minimum'=>1,'maximum'=>2147483647,'default'=>1), 'per_page'=>array('type'=>'integer','minimum'=>1,'maximum'=>100,'default'=>50) );
		$base = array( 'permission_callback'=>array($this,'permission') );
		register_rest_route(RestController::REST_NAMESPACE,'/me/history',array_merge($base,array('methods'=>'GET','callback'=>array($this,'history_list'),'args'=>$list)));
		register_rest_route(RestController::REST_NAMESPACE,'/me/history/(?P<series_id>\d+)',array(
			array_merge($base,array('methods'=>'GET','callback'=>array($this,'history_get'),'args'=>array('series_id'=>$id+array('required'=>true)))),
			array_merge($base,array('methods'=>'PUT','callback'=>array($this,'history_put'),'args'=>array(
				'series_id'=>$id+array('required'=>true), 'chapter_id'=>$id+array('required'=>true), 'page_index'=>$id+array('required'=>true),
				'scroll_percentage'=>array('type'=>'number','minimum'=>0,'maximum'=>100,'default'=>0),
				'expected_revision'=>array('type'=>'integer','minimum'=>0,'maximum'=>PHP_INT_MAX,'required'=>true),
			))),
		));
		register_rest_route(RestController::REST_NAMESPACE,'/me/bookmarks',array(
			array_merge($base,array('methods'=>'GET','callback'=>array($this,'bookmarks_list'),'args'=>$list)),
			array_merge($base,array('methods'=>'POST','callback'=>array($this,'bookmark_put'),'args'=>array('chapter_id'=>$id+array('required'=>true),'page_index'=>$id+array('required'=>true),'label'=>array('type'=>'string','maxLength'=>100,'default'=>'','validate_callback'=>'rest_validate_request_arg','sanitize_callback'=>'sanitize_text_field')))),
		));
		register_rest_route(RestController::REST_NAMESPACE,'/me/bookmarks/(?P<chapter_id>\d+)/(?P<page_index>\d+)',array_merge($base,array('methods'=>'DELETE','callback'=>array($this,'bookmark_delete'),'args'=>array('chapter_id'=>$id+array('required'=>true),'page_index'=>$id+array('required'=>true)))));
		add_filter('rest_post_dispatch',array(self::class,'private_headers'),10,3);
	}
	public function permission(): bool|\WP_Error {
		if (!is_user_logged_in()) return new \WP_Error('mangaverse_login_required',__('Sign in to sync reading state.','wp-mangaverse'),array('status'=>401));
		return current_user_can('read') ? true : new \WP_Error('mangaverse_state_forbidden',__('Reading-state access is unavailable.','wp-mangaverse'),array('status'=>403));
	}
	public static function private_headers($response,$server,$request) {
		if (str_starts_with($request->get_route(),'/'.RestController::REST_NAMESPACE.'/me/')) {
			$response->header('Cache-Control','private, no-store, max-age=0');
			$response->header('Vary','Cookie, Authorization');
		}
		return $response;
	}
	private function failure(): \WP_Error { return new \WP_Error('mangaverse_state_unavailable',__('Reading state is temporarily unavailable.','wp-mangaverse'),array('status'=>503)); }
	/** Single indexed page lookup also verifies chapter/series access. */
	private function target(int $chapter,int $page): object {
		global $wpdb;
		$c=Tables::name('chapters'); $p=Tables::name('pages');
		$row=$wpdb->get_row($wpdb->prepare("SELECT c.* FROM {$c} c INNER JOIN {$p} pg ON pg.chapter_id=c.id AND pg.page_index=%d INNER JOIN {$wpdb->posts} s ON s.ID=c.series_id WHERE c.id=%d AND c.status='published' AND ".Access::sql(get_current_user_id())." AND s.post_type='manga_series' AND s.post_status='publish' AND s.post_password=''",$page,$chapter));
		if ($wpdb->last_error) return $this->failure();
		return $row ?: new \WP_Error('mangaverse_state_target_unavailable',__('This chapter or page is unavailable.','wp-mangaverse'),array('status'=>404));
	}
	private function joins(string $table,bool $history): string {
		global $wpdb;
		$c=Tables::name('chapters'); $p=Tables::name('pages'); $index=$history?'last_page':'page_index';
		return "FROM {$table} u INNER JOIN {$c} c ON c.id=u.chapter_id AND c.series_id=u.series_id INNER JOIN {$p} pg ON pg.chapter_id=c.id AND pg.page_index=u.{$index} INNER JOIN {$wpdb->posts} s ON s.ID=u.series_id WHERE u.user_id=%d AND c.status='published' AND ".Access::sql(get_current_user_id())." AND s.post_type='manga_series' AND s.post_status='publish' AND s.post_password=''";
	}
	private function output(object $row,bool $history): array {
		$data=array('id'=>(int)$row->id,'series_id'=>(int)$row->series_id,'chapter_id'=>(int)$row->chapter_id,'page_index'=>(int)($history?$row->last_page:$row->page_index),'chapter_slug'=>$row->slug,'chapter_number'=>$row->chapter_number,'url'=>add_query_arg('mangaverse_chapter',$row->slug,get_permalink((int)$row->series_id)));
		if ($history) $data+=array('scroll_percentage'=>(float)$row->scroll_percentage,'revision'=>(int)$row->revision,'updated_at'=>$row->updated_at);
		else $data+=array('label'=>(string)$row->label,'created_at'=>$row->created_at);
		return $data;
	}
	public function history_get(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		global $wpdb;
		$sql="SELECT u.*, c.slug, c.chapter_number ".$this->joins(Tables::name('history'),true).' AND u.series_id=%d';
		$row=$wpdb->get_row($wpdb->prepare($sql,get_current_user_id(),(int)$request['series_id']));
		if ($wpdb->last_error) return $this->failure();
		if ($row) return new \WP_REST_Response($this->output($row,true));
		$revision=$wpdb->get_var($wpdb->prepare('SELECT revision FROM '.Tables::name('history').' WHERE user_id=%d AND series_id=%d',get_current_user_id(),(int)$request['series_id']));
		if ($wpdb->last_error) return $this->failure();
		return new \WP_REST_Response(array('unavailable'=>true,'revision'=>null===$revision?0:(int)$revision));
	}
	private function listing(\WP_REST_Request $request,bool $history): \WP_REST_Response|\WP_Error {
		global $wpdb;
		$sql=$this->joins(Tables::name($history?'history':'bookmarks'),$history);
		$args=array(get_current_user_id());
		if ($request['series_id']) { $sql.=' AND u.series_id=%d'; $args[]=(int)$request['series_id']; }
		$total=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) '.$sql,...$args));
		if ($wpdb->last_error) return $this->failure();
		$page=(int)$request['page']; $limit=(int)$request['per_page'];
		if ($page>1 && ($page-1)*$limit>=$total) return new \WP_Error('mangaverse_invalid_page',__('Page exceeds available state.','wp-mangaverse'),array('status'=>400));
		$order=$history?'updated_at':'created_at';
		$rows=$wpdb->get_results($wpdb->prepare("SELECT u.*, c.slug, c.chapter_number {$sql} ORDER BY u.{$order} DESC, u.id DESC LIMIT %d OFFSET %d",...array_merge($args,array($limit,($page-1)*$limit))));
		if ($wpdb->last_error) return $this->failure();
		$response=new \WP_REST_Response(array_map(fn($row)=>$this->output($row,$history),$rows));
		$response->header('X-WP-Total',(string)$total); $response->header('X-WP-TotalPages',(string)ceil($total/$limit));
		return $response;
	}
	public function history_list(\WP_REST_Request $request): \WP_REST_Response|\WP_Error { return $this->listing($request,true); }
	public function bookmarks_list(\WP_REST_Request $request): \WP_REST_Response|\WP_Error { return $this->listing($request,false); }
	public function history_put(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		global $wpdb;
		$row=$this->target((int)$request['chapter_id'],(int)$request['page_index']);
		if ($row instanceof \WP_Error) return $row;
		if ((int)$row->series_id!==(int)$request['series_id']) return new \WP_Error('mangaverse_series_mismatch',__('Chapter does not belong to this series.','wp-mangaverse'),array('status'=>400));
		$table=Tables::name('history'); $user=get_current_user_id(); $revision=(int)$request['expected_revision'];
		$values=array((int)$row->id,(int)$request['page_index'],(float)$request['scroll_percentage'],$user,(int)$row->series_id);
		if (0===$revision) {
			$changed=$wpdb->query($wpdb->prepare("INSERT INTO {$table} (chapter_id,last_page,scroll_percentage,user_id,series_id,revision,updated_at) VALUES (%d,%d,%f,%d,%d,1,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE id=id",...$values));
		} else {
			$changed=$wpdb->query($wpdb->prepare("UPDATE {$table} SET chapter_id=%d,last_page=%d,scroll_percentage=%f,revision=revision+1,updated_at=UTC_TIMESTAMP() WHERE user_id=%d AND series_id=%d AND revision=%d",...array_merge($values,array($revision))));
		}
		if (false===$changed) return $this->failure();
		$current=$this->history_get($request);
		if (0===$changed) return new \WP_Error('mangaverse_history_conflict',__('A newer reading position exists.','wp-mangaverse'),array('status'=>409,'current'=>$current instanceof \WP_REST_Response?$current->get_data():null));
		return $current;
	}
	public function bookmark_put(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		global $wpdb;
		$row=$this->target((int)$request['chapter_id'],(int)$request['page_index']);
		if ($row instanceof \WP_Error) return $row;
		$table=Tables::name('bookmarks');
		$result=$wpdb->query($wpdb->prepare("INSERT INTO {$table} (user_id,series_id,chapter_id,page_index,label) VALUES (%d,%d,%d,%d,%s) ON DUPLICATE KEY UPDATE label=VALUES(label)",get_current_user_id(),(int)$row->series_id,(int)$row->id,(int)$request['page_index'],(string)$request['label']));
		if (false===$result) return $this->failure();
		return new \WP_REST_Response(array('chapter_id'=>(int)$row->id,'page_index'=>(int)$request['page_index'],'label'=>(string)$request['label']));
	}
	public function bookmark_delete(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		global $wpdb;
		$result=$wpdb->delete(Tables::name('bookmarks'),array('user_id'=>get_current_user_id(),'chapter_id'=>(int)$request['chapter_id'],'page_index'=>(int)$request['page_index']));
		return false===$result?$this->failure():new \WP_REST_Response(null,204);
	}
}
