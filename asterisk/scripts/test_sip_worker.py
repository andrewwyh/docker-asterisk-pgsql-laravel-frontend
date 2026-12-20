"""Run in the PBX image with python3 -m unittest test_sip_worker."""
import io
import json
from unittest import TestCase
from unittest.mock import Mock, patch
import sip_store as store
import sip_worker as worker


class DeploymentTest(TestCase):
    def setUp(self):
        self.reg = ('ps_registrations', 'sipgw-1')
        self.auth = ('ps_auths', 'sipgw-1-auth')
        self.old = {self.reg: {'outbound_auth': 'sipgw-1-auth'}, self.auth: {'password': 'test'}}

    def test_no_cli_for_route_update(self):
        new = dict(self.old)
        new[('extensions','abc','9100',1)] = {'app':'NoOp'}
        with patch.object(worker, 'contexts', return_value=False), patch.object(worker, 'cli') as cli:
            worker.verify(None, store.changes(self.old, new))
            cli.assert_not_called()

    def test_only_refresh_the_affected_registration(self):
        new = {**self.old, self.auth: {'password':'updated'}}
        with patch.object(worker, 'contexts', return_value=False), patch.object(worker,'cli',return_value='') as cli, \
             patch.object(worker, 'registrations', return_value={'sipgw-1':'Registered'}), patch('time.sleep'):
            worker.verify(None, store.changes(self.old, new))
            cli.assert_called_once_with('pjsip send register sipgw-1')

    def test_removal_only_reloads_registration_observer(self):
        with patch.object(worker,'contexts',return_value=False), patch.object(worker,'cli',return_value='reloaded successfully') as cli, \
             patch.object(worker,'registrations',return_value={}), patch('time.sleep'):
            worker.verify(None, store.changes(self.old, {}))
            cli.assert_called_once_with('module reload res_pjsip_outbound_registration.so')

    def test_failed_verification_compensates(self):
        with patch.object(store,'connect'), patch.object(worker,'lock'), patch.object(store,'state',return_value={'revision':1}), \
             patch.object(store,'exchange') as exchange, patch.object(worker,'verify',side_effect=[RuntimeError(),None]):
            self.assertEqual(worker.deploy({'revision':2}), 'rolled_back')
            self.assertEqual(exchange.call_count,2)

    def test_unmanaged_keys_are_invalid(self):
        rows = {t: [] for t in store.TABLES}
        rows['ps_endpoints'].append({'id':'100_abc'})
        with self.assertRaises(ValueError):
            store.index(rows)


class ProtocolTest(TestCase):
    def request(self, payload, result='ready', token=b'x' * 64):
        client = Mock()
        client.makefile.return_value = io.BytesIO(token + b'\n' + payload + b'\n')
        bundle = worker.accept(client, {'result': result}, b'x' * 64)
        return bundle, client.sendall

    def test_wrong_token_denies_status_and_apply(self):
        for payload in (b'{"action":"status"}', b'{"revision":1}'):
            bundle, send = self.request(payload, token=b'y' * 64)
            self.assertIsNone(bundle)
            send.assert_not_called()

    def test_status_available_during_deployment(self):
        bundle, send = self.request(b'{"action":"status"}', 'applying')
        self.assertIsNone(bundle)
        self.assertEqual(json.loads(send.call_args.args[0]), {'result': 'applying'})

    def test_apply_ack_and_busy(self):
        data = {'revision': 1, 'rows': {table: [] for table in store.TABLES}}
        raw = json.dumps(data).encode()
        bundle, send = self.request(raw)
        self.assertEqual(bundle, data)
        send.assert_called_once_with(b'accepted\n')
        bundle, send = self.request(raw, 'applying')
        self.assertIsNone(bundle)
        send.assert_called_once_with(b'busy\n')

    def test_oversized_request(self):
        with self.assertRaises(ValueError):
            self.request(b' ' * 1048576)
