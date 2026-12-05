import importlib.util,json,sys,tempfile,unittest
from pathlib import Path
from unittest.mock import patch
from types import SimpleNamespace
sys.path.insert(0,str(Path(__file__).parent))
spec=importlib.util.spec_from_file_location('practice_runner',Path(__file__).with_name('run.py'))
m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)

class Tests(unittest.TestCase):
 def test_success_updates_before_reset_and_does_not_reset_twice(self):
  with tempfile.TemporaryDirectory() as tmp:
   state=Path(tmp);area=state/'upgrades'/m.update.STAGE;area.mkdir(parents=True)
   receipt={'month':'2026-12','children':[{}],'email':'fixture@example.invalid','password':'synthetic-password','retired_facility_id':2}
   calls=[]
   with patch.object(m.update,'STATE',state),patch.object(m.update,'main',side_effect=lambda:calls.append('update')),patch.object(m.subprocess,'run',side_effect=lambda *a,**kw:(calls.append('reset') or SimpleNamespace(returncode=0,stdout=json.dumps(receipt),stderr=''))):
    m.main('2026-12');m.main('2026-12')
   self.assertEqual(calls,['update','reset','update'])
   self.assertNotIn('password',m.update.read(area/'practice-reset-completed.json'))
 def test_reset_failure_keeps_an_in_progress_marker_and_is_never_retried(self):
  with tempfile.TemporaryDirectory() as tmp:
   state=Path(tmp);area=state/'upgrades'/m.update.STAGE;area.mkdir(parents=True)
   with patch.object(m.update,'STATE',state),patch.object(m.update,'main'),patch.object(m.subprocess,'run',return_value=SimpleNamespace(returncode=1,stdout='',stderr='synthetic failure')) as run:
    with self.assertRaises(RuntimeError):m.main('2026-12')
    with self.assertRaises(RuntimeError):m.main('2026-12')
    self.assertEqual(run.call_count,1)
   self.assertTrue((area/'practice-reset-started.json').is_file())
   self.assertFalse((area/'practice-reset-completed.json').exists())
 def test_invalid_month_never_updates_or_resets(self):
  with patch.object(m.update,'main') as update,patch.object(m.subprocess,'run') as run:
   with self.assertRaises(ValueError):m.main('2026-13')
   update.assert_not_called();run.assert_not_called()
 def test_completed_reset_cannot_silently_switch_month(self):
  with tempfile.TemporaryDirectory() as tmp:
   state=Path(tmp);area=state/'upgrades'/m.update.STAGE;area.mkdir(parents=True)
   m.update.write(area/'practice-reset-completed.json',{'month':'2026-11'})
   with patch.object(m.update,'STATE',state),patch.object(m.update,'main'),patch.object(m.subprocess,'run') as run:
    with self.assertRaises(RuntimeError):m.main('2026-12')
    run.assert_not_called()

if __name__=='__main__':unittest.main()
