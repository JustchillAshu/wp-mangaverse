(function(scope) {
  'use strict';
  class ReaderState {
    constructor(options) {
      Object.assign(this,options);
      this.ui=document.getElementById('mv-reader-state');
      this.status=document.getElementById('mv-reader-sync-status');
      this.resumeButton=document.getElementById('mv-reader-resume');
      this.bookmarkButton=document.getElementById('mv-reader-bookmark');
      this.label=document.getElementById('mv-reader-bookmark-label');
      this.list=document.getElementById('mv-reader-bookmarks');
      this.retry=document.getElementById('mv-reader-sync-retry');
      this.conflictUI=document.getElementById('mv-reader-conflict');
      this.more=document.getElementById('mv-reader-bookmarks-more');
      this.cache={progress:null,bookmarks:[],ops:[]}; this.user=0; this.canSync=false;
      this.sequence=0; this.generation=0; this.ready=false; this.storageOK=true; this.cloud=null; this.busy=false;
      this.sessionPromise=this.session();
      this.resumeButton.addEventListener('click',()=>{if(this.saved)this.resume(this.saved);});
      this.bookmarkButton.addEventListener('click',()=>this.toggleBookmark());
      this.retry.addEventListener('click',async()=>{this.sessionPromise=this.session();await this.enter(this.chapter);});
      document.getElementById('mv-reader-use-device').addEventListener('click',()=>{
        if(this.cache.progress){this.cache.progress.base_revision=this.cloud?.revision||0;this.cache.progress.dirty=true;this.conflict=false;this.conflictUI.hidden=true;this.persist();this.flush();}
      });
      document.getElementById('mv-reader-use-cloud').addEventListener('click',()=>{
        this.cache.progress=this.cloud?.unavailable?null:this.cloud?{...this.cloud,base_revision:this.cloud.revision,dirty:false}:null;
        this.saved=this.cache.progress;this.conflict=false;this.conflictUI.hidden=true;this.persist();this.draw();if(this.saved)this.resume(this.saved);this.flush();
      });
      this.more.addEventListener('click',()=>this.loadBookmarks(this.bookmarkPage+1).catch(()=>this.message(this.text.syncPending,true)));
      window.addEventListener('online',()=>{if(this.canSync)this.flush();else this.retry.click();});
      document.addEventListener('visibilitychange',()=>{if(document.hidden){this.persist();this.flush();}});
    }
    message(value,pending=false){this.status.textContent=this.storageOK?value:(this.canSync?value+' ':'')+this.text.storageUnavailable;this.retry.hidden=!pending;}
    scheduleSync(delay=1500){if(this.timer)return;this.timer=setTimeout(()=>{this.timer=null;this.flush();},delay);}
    async session(){
      try{
        const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),12000);
        let response;try{response=await fetch(this.sessionURL,{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal});}finally{clearTimeout(timer);}
        if(!response.ok)throw new Error('Session unavailable');
        const result=await response.json(), data=result.data;
        if(!result.success||!Number.isInteger(data.user_id))throw new Error('Invalid session');
        this.user=data.user_id;this.canSync=data.can_sync===true;this.nonce=data.nonce;
        this.scope=String(this.user);
      }catch{
        this.canSync=false;
        try{let token=sessionStorage.getItem('mv-reader-offline-scope');if(!token){token=Date.now()+'-'+Math.random().toString(36).slice(2);sessionStorage.setItem('mv-reader-offline-scope',token);}this.scope='offline-'+token;}catch{this.scope='offline-visit';}
      }
    }
    async request(path,method='GET',body,refresh=true,keepalive=false){
      if(this.user!==this.owner){this.canSync=false;throw new Error('Account changed');}
      const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),12000);
      let response;try{response=await fetch(this.apiURL(path),{method,credentials:'same-origin',cache:'no-store',keepalive,signal:controller.signal,headers:{'X-WP-Nonce':this.nonce,'Content-Type':'application/json'},body:body===undefined?undefined:JSON.stringify(body)});}finally{clearTimeout(timer);}
      const data=response.status===204?null:await response.json();
      if((response.status===401||response.status===403)&&refresh){const old=this.user;await this.session();if(this.user!==old){this.canSync=false;this.ready=false;this.ui.hidden=false;this.list.replaceChildren();this.label.value='';this.resumeButton.hidden=true;this.bookmarkButton.disabled=true;this.conflictUI.hidden=true;throw new Error('Account changed');}if(this.canSync)return this.request(path,method,body,false,keepalive);}
      if(!response.ok){const error=new Error('State unavailable');error.status=response.status;error.current=data?.data?.current;throw error;}
      return {data,response};
    }
    persist(){
      if(!this.key)return;
      try{localStorage.setItem(this.key,JSON.stringify(this.cache));}catch{this.storageOK=false;}
    }
    validItem(value){
      if(!value||!Number.isInteger(value.chapter_id)||value.chapter_id<1||!Number.isInteger(value.page_index)||value.page_index<1||typeof value.chapter_slug!=='string'||typeof value.url!=='string')return false;
      try{return new URL(value.url,location.href).origin===location.origin;}catch{return false;}
    }
    async enter(chapter){
      if(!chapter)return;
      this.chapter=chapter;this.ready=false;this.ui.hidden=true;this.conflict=false;this.conflictUI.hidden=true;
      clearTimeout(this.timer);this.timer=null;
      const generation=++this.generation;await this.sessionPromise;if(generation!==this.generation)return;
      this.key='mangaverse-state-v1:'+this.scope+':'+this.series;
      this.owner=this.user;this.baseRevision=0;
      this.cache={progress:null,bookmarks:[],ops:[]};
      try{
        let cache;try{cache=JSON.parse(localStorage.getItem(this.key)||'null');}catch(error){if(error instanceof SyntaxError){localStorage.removeItem(this.key);}else throw error;}
        if(cache&&Array.isArray(cache.bookmarks)&&Array.isArray(cache.ops)){
          const p=cache.progress;
          this.cache={progress:this.validItem(p)&&Number.isInteger(p.base_revision)&&p.base_revision>=0&&Number.isFinite(p.scroll_percentage)&&p.scroll_percentage>=0&&p.scroll_percentage<=100?{...p,dirty:p.dirty===true}:null,bookmarks:cache.bookmarks.filter(item=>this.validItem(item)&&typeof item.label==='string'),ops:cache.ops.filter(op=>['add','delete'].includes(op?.type)&&this.validItem(op.item)&&typeof op.item.label==='string'&&Number.isSafeInteger(op.seq)&&op.seq>0)};
        }
      }catch{this.storageOK=false;}
      if(Number.isSafeInteger(this.cache.progress?.seq))this.sequence=Math.max(this.sequence,this.cache.progress.seq);
      for(const op of this.cache.ops)this.sequence=Math.max(this.sequence,op.seq);
      this.saved=this.cache.progress;this.cloud=null;this.bookmarkPage=0;
      if(this.canSync){
        try{
          const {data:cloud}=await this.request('/me/history/'+this.series);
          if(generation!==this.generation)return;this.cloud=cloud;
          const local=this.cache.progress;
          if(local?.dirty&&local.base_revision!==(cloud?.revision||0)){
            if(cloud&&!cloud.unavailable&&cloud.chapter_id===local.chapter_id&&cloud.page_index===local.page_index&&Math.abs(cloud.scroll_percentage-local.scroll_percentage)<.1){this.cache.progress={...cloud,base_revision:cloud.revision,dirty:false};}
            else{this.conflict=true;this.conflictUI.hidden=false;}
          }else if(!local?.dirty){this.cache.progress=cloud&&!cloud.unavailable?{...cloud,base_revision:cloud.revision,dirty:false}:null;}
          this.baseRevision=cloud?.revision||0;this.saved=this.cache.progress;
          await this.loadBookmarks(1,generation);
          if(generation!==this.generation)return;
          this.message(this.conflict?this.text.conflict:this.text.synced,this.conflict);
        }catch{if(generation!==this.generation)return;this.message(this.text.syncPending,true);}
      }else this.message(this.scope.startsWith('offline-')?this.text.syncPending:this.text.deviceSaved,this.scope.startsWith('offline-'));
      this.ready=true;this.ui.hidden=false;this.bookmarkButton.disabled=false;this.startPosition=this.current();this.moved=false;
      this.persist();this.draw();
      if(this.canSync&&!this.conflict)this.flush();
      this.observe(this.current());
    }
    leave(){this.observe(this.current());this.persist();this.ready=false;this.ui.hidden=true;clearTimeout(this.timer);this.timer=null;this.flush(true);}
    observe(position){
      if(!this.ready||!position||position.chapter_id!==this.chapter.id)return;
      const start=this.startPosition;
      if(start&&(position.page_index!==start.page_index||Math.abs(position.scroll_percentage-start.scroll_percentage)>1))this.moved=true;
      const old=this.cache.progress;
      if(old&&!this.moved){this.drawButton(position);return;}
      if(old&&old.chapter_id===position.chapter_id&&old.page_index===position.page_index&&Math.abs(old.scroll_percentage-position.scroll_percentage)<1){this.drawButton(position);return;}
      this.cache.progress={...position,base_revision:old?.base_revision??this.baseRevision??0,dirty:this.canSync,seq:++this.sequence,saved_at:Date.now()};
      this.persist();this.drawButton(position);
      this.message(this.canSync?this.text.syncPending:this.text.deviceSaved,this.canSync);
      if(this.canSync)this.scheduleSync();
    }
    drawButton(position=this.current()){
      const exists=position&&this.cache.bookmarks.some(item=>item.chapter_id===position.chapter_id&&item.page_index===position.page_index);
      this.bookmarkButton.textContent=exists?this.text.removeBookmark:this.text.bookmark;
      this.bookmarkButton.setAttribute('aria-pressed',String(Boolean(exists)));
    }
    draw(){
      this.resumeButton.hidden=!this.saved||this.saved.unavailable===true;
      this.drawButton();this.list.replaceChildren();
      for(const item of this.cache.bookmarks){
        const row=document.createElement('li'),link=document.createElement('button');link.type='button';
        link.textContent=(item.label?item.label+' — ':'')+this.text.page.replace('%s',item.page_index)+' ('+item.chapter_slug+')';
        link.addEventListener('click',()=>this.resume(item));row.append(link);this.list.append(row);
      }
      if(!this.cache.bookmarks.length){const row=document.createElement('li');row.textContent=this.text.emptyBookmarks;this.list.append(row);}
    }
    async loadBookmarks(page=1,generation=this.generation){
      const {data,response}=await this.request('/me/bookmarks?series_id='+this.series+'&per_page=50&page='+page);
      if(generation!==this.generation)return;
      const pending=this.cache.ops;
      if(page===1)this.cache.bookmarks=[];
      for(const item of data)if(!this.cache.bookmarks.some(old=>old.chapter_id===item.chapter_id&&old.page_index===item.page_index))this.cache.bookmarks.push(item);
      for(const op of pending){this.cache.bookmarks=this.cache.bookmarks.filter(item=>item.chapter_id!==op.item.chapter_id||item.page_index!==op.item.page_index);if(op.type==='add')this.cache.bookmarks.unshift(op.item);}
      this.bookmarkPage=page;this.more.hidden=page>=Number(response.headers.get('X-WP-TotalPages'));
      this.persist();this.draw();
    }
    toggleBookmark(){
      const position=this.current();if(!this.ready||!position)return;
      const exists=this.cache.bookmarks.some(item=>item.chapter_id===position.chapter_id&&item.page_index===position.page_index);
      if(!exists&&!this.canSync&&this.cache.bookmarks.length>=100){this.message(this.text.bookmarkLimit);return;}
      const item={...position,label:this.label.value.trim().slice(0,100)};
      this.cache.bookmarks=this.cache.bookmarks.filter(old=>old.chapter_id!==item.chapter_id||old.page_index!==item.page_index);
      if(!exists)this.cache.bookmarks.unshift(item);
      if(this.canSync){this.cache.ops=this.cache.ops.filter(op=>op.item.chapter_id!==item.chapter_id||op.item.page_index!==item.page_index);this.cache.ops.push({type:exists?'delete':'add',item,seq:++this.sequence});}
      this.persist();this.draw();this.message(this.canSync?this.text.syncPending:this.text.deviceSaved,this.canSync);this.flush();
    }
    async flush(keepalive=false){
      if(!this.canSync||this.busy||!this.key)return;
      this.busy=true;
      const key=this.key,owner=this.owner;
      try{
        const progress=this.cache.progress?{...this.cache.progress}:null;
        if(progress?.dirty&&!this.conflict){
          const {data}=await this.request('/me/history/'+this.series,'PUT',{chapter_id:progress.chapter_id,page_index:progress.page_index,scroll_percentage:progress.scroll_percentage,expected_revision:progress.base_revision},true,keepalive);
          if(this.key!==key||this.owner!==owner)return;
          this.baseRevision=data.revision;
          if(this.cache.progress?.seq===progress.seq)this.cache.progress={...data,base_revision:data.revision,dirty:false};
          else if(this.cache.progress)this.cache.progress.base_revision=data.revision;
        }
        for(const op of [...this.cache.ops]){
          if(op.type==='add')await this.request('/me/bookmarks','POST',{chapter_id:op.item.chapter_id,page_index:op.item.page_index,label:op.item.label},true,keepalive);
          else await this.request('/me/bookmarks/'+op.item.chapter_id+'/'+op.item.page_index,'DELETE',undefined,true,keepalive);
          if(this.key!==key||this.owner!==owner)return;
          this.cache.ops=this.cache.ops.filter(item=>item.seq!==op.seq);
        }
        this.persist();this.message(this.conflict?this.text.conflict:this.text.synced,this.conflict);
      }catch(error){
        if(this.key!==key||this.owner!==owner)return;
        if(error.status===409){this.cloud=error.current;this.conflict=true;this.conflictUI.hidden=false;this.message(this.text.conflict,true);}
        else this.message(this.text.syncPending,true);
        this.persist();
      }finally{this.busy=false;if((this.cache.progress?.dirty||this.cache.ops.length)&&!this.conflict&&!keepalive)this.scheduleSync(5000);}
    }
  }
  scope.MangaverseReaderState=ReaderState;
})(window);
