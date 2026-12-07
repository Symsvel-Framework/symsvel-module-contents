<script lang="ts">
  import { page } from '$app/state';
  import PublicPage from '../../../../PublicPage.svelte';
  const locale=$derived(page.params.locale??'');
  const slug=$derived(page.params.slug??'');
</script>
<PublicPage {locale} {slug}/>
