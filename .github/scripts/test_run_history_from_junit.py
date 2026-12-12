"""Every test's duration from ParaTest's JUnit files, as PHPUnit's test run history (.phpunit.cache/test-run-history).

ParaTest's duration sharding (--shard-test-distribution=duration) and --order-by=duration-descending read it. The ids
are PHPUnit's sort ids: "Class::method", plus " with data set ..." for a data provider's case - the same as JUnit's
class + name. Usage: test_run_history_from_junit.py junit-1.xml junit-2.xml ... > test-run-history
"""
import json
import sys
import xml.etree.ElementTree as ET

times = {}
for path in sys.argv[1:]:
    for case in ET.parse(path).getroot().iter('testcase'):
        test_class, name = case.get('class'), case.get('name')
        if test_class and name:
            times[f'{test_class}::{name}'] = round(float(case.get('time', '0')), 3)

if not times:
    sys.exit('No test cases in the JUnit files')

json.dump({'version': 2, 'defects': [], 'times': times}, sys.stdout, ensure_ascii=False)
